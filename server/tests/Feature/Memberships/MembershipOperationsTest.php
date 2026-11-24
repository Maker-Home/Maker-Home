<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\Memberships;
use App\Contracts\People\Households;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\MembershipService;
use App\Support\ActedBy;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Memberships\MembershipFilter;
use App\Support\Memberships\MembershipView;
use App\Support\Memberships\NewMembership;
use Illuminate\Support\Facades\DB;
use Tests\ApiTestCase;

/**
 * The operations on memberships (docs/design.md MEM-6, MEM-11, PRM-15, SEC-10, ADM-1): assignMembership
 * with its reauthentication, readMembership and listPersonMemberships for a member's own and what a
 * relationship gives, through the real permission function, and listMemberships with its filters, each
 * answered as it declares with standing derived as it is read, never stored along the way, and with
 * another person's records answered as not found.
 */
final class MembershipOperationsTest extends MembershipsTestCase
{
    /** The fields of a membership as a caller who is not an admin is given it, in their order. */
    private const array FIELDS = ['id', 'etag', 'person', 'plan', 'householdId', 'startedOn', 'paidThrough', 'endsOn', 'canceledAt', 'standing', 'assignedWithoutCharge', 'inChargeElsewhere', 'lastBroughtAt', 'renewsByInvoice', 'freeMonthsLeft', 'pendingPlanChange', 'createdAt', 'updatedAt'];

    /** The fields of a membership as its payer is given it: the people on the plan and its invitations among them (MEM-2). */
    private const array PAYER_FIELDS = ['id', 'etag', 'person', 'plan', 'householdId', 'startedOn', 'paidThrough', 'endsOn', 'canceledAt', 'standing', 'assignedWithoutCharge', 'inChargeElsewhere', 'lastBroughtAt', 'renewsByInvoice', 'freeMonthsLeft', 'pendingPlanChange', 'people', 'invitations', 'createdAt', 'updatedAt'];

    /** The fields of a membership as an admin who records for their own work is given it: why its renewal is held among them. */
    private const array ADMIN_FIELDS = ['id', 'etag', 'person', 'plan', 'householdId', 'startedOn', 'paidThrough', 'endsOn', 'canceledAt', 'standing', 'assignedWithoutCharge', 'assignment', 'endReason', 'graceExtension', 'inChargeElsewhere', 'lastBroughtAt', 'renewalHoldReasons', 'freeMonthsLeft', 'pendingPlanChange', 'people', 'invitations', 'createdAt', 'updatedAt'];

    public function test_an_admin_assigns_a_sponsored_membership_and_it_is_good_from_today(): void
    {
        [$admin, $as] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $holder = $this->people->person();
        $plan = $this->fixture->plan();

        $response = $this->callOperationFromRead('POST', '/api/v1/memberships', [
            'personId' => $holder->public_id,
            'planId' => $plan->public_id,
            'withoutCharge' => true,
            'reason' => 'A scholarship for the term.',
            'endsOn' => $this->fixture->day(60),
        ], $this->keyed($as));

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(self::ADMIN_FIELDS, array_keys((array) $response->json()));
        $response->assertJsonPath('person.id', $holder->public_id)->assertJsonPath('person.name', $holder->display_name)
            ->assertJsonPath('plan.id', $plan->public_id)->assertJsonPath('standing', 'good')
            ->assertJsonPath('startedOn', $this->fixture->day(0))->assertJsonPath('paidThrough', $this->fixture->day(60))
            ->assertJsonPath('endsOn', $this->fixture->day(60))->assertJsonPath('assignedWithoutCharge', true)
            ->assertJsonPath('assignment.reason', 'A scholarship for the term.')
            ->assertJsonPath('assignment.assignedByPersonId', $admin->public_id)->assertJsonPath('inChargeElsewhere', false)
            ->assertJsonPath('householdId', null)->assertJsonPath('canceledAt', null);
        $this->assertSame([['fresh' => 'recent', 'operation' => 'assignMembership']], ApiTestCase::withoutTags(array_map(static fn (array $asked): array => ['fresh' => $asked[0]->value, 'operation' => $asked[1]], $this->reauthentications->asked)));
        $entry = DB::table('audit_entries')->where('record_type', 'membership')->where('record_public_id', (string) $response->json('id'))->sole();
        $this->assertSame([$admin->public_id, 'assignMembership'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_an_assignment_without_a_reauthentication_or_the_permission_is_refused_and_writes_nothing(): void
    {
        [, $as] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd]);
        [, $plain] = $this->signedIn([Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView]);
        $body = ['personId' => $this->people->person()->public_id, 'planId' => $this->fixture->plan()->public_id, 'withoutCharge' => true, 'reason' => 'Helps every week.'];
        $before = DB::table('memberships')->count();

        $this->callOperationFromRead('POST', '/api/v1/memberships', $body, $this->keyed($plain))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->reauthentications->given = false;
        $this->callOperationFromRead('POST', '/api/v1/memberships', $body, $this->keyed($as))->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame($before, DB::table('memberships')->count());
    }

    public function test_a_repeat_with_the_same_idempotency_key_assigns_once_and_is_answered_with_the_first_answer(): void
    {
        [, $as] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd]);
        $holder = $this->people->person();
        $headers = [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value];
        $body = ['personId' => $holder->public_id, 'planId' => $this->fixture->plan()->public_id, 'withoutCharge' => true, 'reason' => 'Helps every week.'];

        $first = $this->callOperationFromRead('POST', '/api/v1/memberships', $body, $headers)->assertStatus(201);
        $again = $this->callOperationFromRead('POST', '/api/v1/memberships', $body, $headers)->assertStatus(201);
        $this->callOperationFromRead('POST', '/api/v1/memberships', [...$body, 'reason' => 'Another reason.'], $headers)->assertStatus(409)->assertJsonPath('error.code', 'idempotencyKeyReused');

        $this->assertSame($first->json('id'), $again->json('id'));
        $this->assertSame([(string) $first->json('id')], $this->stored(Membership::class)->where('person_id', $holder->id)->pluck('public_id')->all(), 'The person holds one membership, announced once.');
        $this->assertCount(1, $this->announced(HookName::MembershipStarted, (string) $first->json('id')));
    }

    public function test_a_page_kept_to_the_people_a_caller_may_name_judges_a_household_membership_by_its_payer_now(): void
    {
        ['membership' => $membership, 'household' => $household, 'payer' => $holder, 'adult' => $payer] = $this->fixture->family();
        $this->assertTrue($this->app->make(Households::class)->changePayer($household, $payer));
        $aloneHolder = $this->people->person();
        $alone = $this->fixture->inGoodStanding(holder: $aloneHolder);
        $service = $this->app->make(MembershipService::class);
        $listed = static fn (Page $page): array => array_map(static fn (MembershipView $view): string => (string) $view->membership->public_id, $page->items);

        $byPayer = $service->page(new MembershipFilter, new PageRequest(null, 10), [$payer]);
        $byHolder = $service->page(new MembershipFilter, new PageRequest(null, 10), [$holder, $aloneHolder]);

        $this->assertInstanceOf(Page::class, $byPayer);
        $this->assertInstanceOf(Page::class, $byHolder);
        $this->assertSame([$membership->public_id], $listed($byPayer), 'The household\'s membership is answered as its payer\'s, so it is shown where the payer may be named.');
        $this->assertContains($alone->public_id, $listed($byHolder));
        $this->assertNotContains($membership->public_id, $listed($byHolder), 'Where the payer may not be named it is left out, though its first holder may be.');
        $this->assertNotSame($holder->id, $payer->id);
    }

    public function test_an_unknown_person_or_plan_is_an_unknown_reference_and_bad_input_is_malformed(): void
    {
        [, $as] = $this->signedIn([Permission::MembersFreeMonthGrantCreate, Permission::MembersFreeMonthGrantDelete, Permission::MembersMembershipCreate, Permission::MembersMembershipEnd]);
        $plan = $this->fixture->plan();
        $person = $this->people->person();
        $before = DB::table('memberships')->count();

        $this->callOperationFromRead('POST', '/api/v1/memberships', ['personId' => $this->unknownId()->value, 'planId' => $plan->public_id, 'withoutCharge' => true, 'reason' => 'Nobody.'], $this->keyed($as))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperationFromRead('POST', '/api/v1/memberships', ['personId' => $person->public_id, 'planId' => $this->unknownId()->value, 'withoutCharge' => true, 'reason' => 'No plan.'], $this->keyed($as))
            ->assertStatus(422)->assertJsonPath('error.code', 'unknownReference')->assertJsonStructure(['error' => ['fields' => ['planId']]]);
        $this->callOperationFromRead('POST', '/api/v1/memberships', ['personId' => $person->public_id, 'planId' => $plan->public_id, 'withoutCharge' => true, 'reason' => 'Late.', 'endsOn' => $this->fixture->day(-1)], $this->keyed($as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $this->callOperationFromRead('POST', '/api/v1/memberships', ['personId' => $person->public_id, 'planId' => $plan->public_id, 'withoutCharge' => 'yes', 'reason' => 'Not a yes or no.'], $this->keyed($as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['withoutCharge']]]);
        $this->callOperationFromRead('POST', '/api/v1/memberships', ['personId' => $person->public_id, 'planId' => $plan->public_id, 'withoutCharge' => true, 'reason' => 'Extra.', 'price' => 0], $this->keyed($as))
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['price']]]);
        $this->assertSame($before, DB::table('memberships')->count());
    }

    public function test_a_member_reads_their_own_membership_and_another_persons_is_not_found(): void
    {
        $membership = $this->fixture->inGrace();
        $holder = $this->holderOf($membership);
        [, $own] = $this->signedInWithPersonalToken(person: $holder);
        [, $other] = $this->signedIn();

        $response = $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own);

        $response->assertStatus(200);
        $this->assertSame(self::PAYER_FIELDS, array_keys((array) $response->json()), 'A personal token reaches what its person reaches, the people on the plan they pay for among it.');
        $response->assertJsonPath('standing', 'grace')->assertJsonPath('paidThrough', $this->fixture->day(-3))->assertJsonPath('startedOn', $this->fixture->day(-33))
            ->assertJsonPath('assignment', null)->assertJsonPath('person.id', $holder->public_id);
        $notTheirs = $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $other);
        $missing = $this->callOperation('GET', '/api/v1/memberships/'.$this->unknownId()->value, headers: $other);
        $notTheirs->assertStatus(404);
        $missing->assertStatus(404);
        $this->assertSame($missing->getContent(), $notTheirs->getContent());
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id.'?fields=all', headers: $own)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['fields']]]);
    }

    public function test_each_relationship_reads_a_membership_as_the_permission_function_answers_and_only_admins_see_why_it_was_assigned(): void
    {
        ['household' => $household, 'payer' => $payer, 'adult' => $holder, 'minor' => $minor] = $this->people->household();
        $otherAdult = $this->people->person(45);
        $this->assertTrue($this->app->make(Households::class)->add($household, $otherAdult));
        [$admin] = $this->signedIn();
        $membership = $this->app->make(Memberships::class)->assign($holder, $this->fixture->plan(4), 'Sponsored for the family.', null, ActedBy::person($admin));
        $this->assertInstanceOf(Membership::class, $membership);
        $guardianAndMinor = $this->people->guardianAndMinor();
        $minorsOwn = $this->fixture->inGoodStanding(holder: $guardianAndMinor['minor']);
        [, $asHolder] = $this->signedIn(person: $holder);
        [, $asPayer] = $this->signedIn(person: $payer);
        [, $asOtherAdult] = $this->signedIn(person: $otherAdult);
        [, $asMinor] = $this->signedIn(person: $minor);
        [, $asGuardian] = $this->signedIn(person: $guardianAndMinor['guardian']);
        [, $asStranger] = $this->signedIn();
        [, $asAdmin] = $this->signedIn([Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $path = '/api/v1/memberships/'.$membership->public_id;

        foreach (['own' => $asHolder, 'payer' => $asPayer, 'household adult' => $asOtherAdult] as $relationship => $as) {
            $read = $this->callOperation('GET', $path, headers: $as)->assertStatus(200);
            $this->assertSame($relationship === 'payer' ? self::PAYER_FIELDS : self::FIELDS, array_keys((array) $read->json()), $relationship);
            $read->assertJsonPath('householdId', $household->public_id)->assertJsonPath('standing', 'good');
            $read->assertJsonPath('assignedWithoutCharge', true);
            $this->assertArrayNotHasKey('assignment', (array) $read->json(), "The {$relationship} reads that it is sponsored and not the admin's reason or name.");
        }
        $asAdminRead = $this->callOperation('GET', $path, headers: $asAdmin)->assertStatus(200);
        $asAdminRead->assertJsonPath('assignedWithoutCharge', true);
        $this->assertSame(['reason' => 'Sponsored for the family.', 'assignedByPersonId' => $admin->public_id], ApiTestCase::withoutTags($asAdminRead->json('assignment')));
        $asAdminRead->assertJsonPath('endReason', null);

        $missing = $this->callOperation('GET', '/api/v1/memberships/'.$this->unknownId()->value, headers: $asStranger)->assertStatus(404);
        foreach (['a minor of the household' => [$asMinor, $path], 'a stranger' => [$asStranger, $path], 'a guardian' => [$asGuardian, '/api/v1/memberships/'.$minorsOwn->public_id]] as $relationship => [$as, $read]) {
            $this->assertSame($missing->getContent(), $this->callOperation('GET', $read, headers: $as)->assertStatus(404)->getContent(), $relationship);
        }
    }

    public function test_a_persons_memberships_are_what_they_hold_and_each_relationship_lists_them_as_the_permission_function_answers(): void
    {
        ['membership' => $family, 'payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->fixture->family();
        $own = $this->fixture->lapsed();
        $holder = $this->holderOf($own);
        [, $asHolder] = $this->signedIn(person: $holder);
        [, $asAdult] = $this->signedIn(person: $adult);
        [, $asMinor] = $this->signedInWithPersonalToken(person: $minor);

        $mine = $this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/memberships', headers: $asHolder);
        $mine->assertStatus(200);
        $this->assertSame([[$own->public_id, 'lapsed']], array_map(static fn (array $item): array => [$item['id'], $item['standing']], (array) $mine->json('items')));
        $this->assertNull($mine->json('nextCursor'));
        $theirs = $this->callOperation('GET', '/api/v1/people/'.$minor->public_id.'/memberships', headers: $asMinor)->assertStatus(200);
        $this->assertSame([], $theirs->json('items'), 'A covered person holds no membership, so none is listed for them and no empty one is answered.');
        $payers = $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/memberships', headers: $asAdult)->assertStatus(200);
        $this->assertSame([$family->public_id], array_column((array) $payers->json('items'), 'id'), 'Another adult of the household reads the holder\'s.');
        $this->assertSame(self::FIELDS, array_keys((array) $payers->json('items.0')));

        $missing = $this->callOperation('GET', '/api/v1/people/'.$this->unknownId()->value.'/memberships', headers: $asHolder)->assertStatus(404);
        $this->assertSame($missing->getContent(), $this->callOperation('GET', '/api/v1/people/'.$minor->public_id.'/memberships', headers: $asHolder)->assertStatus(404)->getContent());
        $this->assertSame($missing->getContent(), $this->callOperation('GET', '/api/v1/people/'.$payer->public_id.'/memberships', headers: $asMinor)->assertStatus(404)->getContent(), 'A minor reads nothing of the payer\'s account.');
        $this->callOperation('GET', '/api/v1/people/'.$holder->public_id.'/memberships?standing=good', headers: $asHolder)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['standing']]]);
    }

    public function test_memberships_are_listed_by_plan_and_by_the_standing_derived_as_they_are_read(): void
    {
        $plan = $this->fixture->plan();
        $good = $this->fixture->inGoodStanding($plan);
        $grace = $this->fixture->inGrace($plan);
        $lapsed = $this->fixture->lapsed($plan);
        $pending = $this->app->make(Memberships::class)->open(new NewMembership($this->people->person(), $plan));
        $this->assertInstanceOf(Membership::class, $pending);
        [, $as] = $this->signedIn([Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $entries = $this->auditEntries();
        $base = '/api/v1/memberships?planId='.$plan->public_id;

        $all = $this->callOperation('GET', $base, headers: $as)->assertStatus(200);
        $this->assertSame([$pending->public_id, $lapsed->public_id, $grace->public_id, $good->public_id], array_column((array) $all->json('items'), 'id'), 'The newest first.');
        foreach (['good' => $good, 'grace' => $grace, 'lapsed' => $lapsed, 'pending' => $pending] as $standing => $membership) {
            $only = $this->callOperation('GET', $base.'&standing='.$standing, headers: $as)->assertStatus(200);
            $this->assertSame([$membership->public_id], array_column((array) $only->json('items'), 'id'), $standing);
            $this->assertNull($only->json('nextCursor'));
        }
        $byPaid = $this->callOperation('GET', $base.'&sort=paidThrough', headers: $as);
        $this->assertSame([$lapsed->public_id, $grace->public_id, $good->public_id, $pending->public_id], array_column((array) $byPaid->json('items'), 'id'));
        $byStart = $this->callOperation('GET', $base.'&sort=-startedOn', headers: $as);
        $this->assertSame([$pending->public_id, $good->public_id, $grace->public_id, $lapsed->public_id], array_column((array) $byStart->json('items'), 'id'));

        $this->assertSame($entries, $this->auditEntries(), 'Listing stored nothing.');

        $this->travel(30)->days();
        [, $asLater] = $this->signedIn([Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $entries = $this->auditEntries();
        $later = $this->callOperation('GET', $base.'&standing=grace', headers: $asLater)->assertStatus(200);
        $this->assertSame([$good->public_id], array_column((array) $later->json('items'), 'id'), 'A month on, the good one is in grace.');
        $this->assertSame($entries, $this->auditEntries(), 'Listing stored nothing.');
    }

    public function test_a_list_kept_to_a_standing_is_paged_with_a_cursor_and_by_household(): void
    {
        $plan = $this->fixture->plan();
        $first = $this->fixture->lapsed($plan);
        $this->fixture->inGoodStanding($plan);
        $second = $this->fixture->lapsed($plan);
        $this->fixture->inGoodStanding($plan);
        ['membership' => $family, 'household' => $household] = $this->fixture->family();
        [, $as] = $this->signedIn([Permission::MembersReferralView, Permission::MembersMembershipView, Permission::MembersFreeMonthGrantView, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $base = '/api/v1/memberships?planId='.$plan->public_id.'&standing=lapsed&limit=1';

        $page = $this->callOperation('GET', $base, headers: $as)->assertStatus(200);
        $this->assertSame([$second->public_id], array_column((array) $page->json('items'), 'id'));
        $cursor = $page->json('nextCursor');
        $this->assertIsString($cursor);
        $next = $this->callOperation('GET', $base.'&cursor='.urlencode($cursor), headers: $as);
        $this->assertSame([$first->public_id], array_column((array) $next->json('items'), 'id'));
        $this->assertNull($next->json('nextCursor'));

        $byHousehold = $this->callOperation('GET', '/api/v1/memberships?householdId='.$household->public_id, headers: $as);
        $this->assertSame([$family->public_id], array_column((array) $byHousehold->json('items'), 'id'));
        $this->assertSame($household->public_id, $byHousehold->json('items.0.householdId'));
    }

    public function test_listing_refuses_what_its_declarations_refuse(): void
    {
        [, $member] = $this->signedIn();
        [, $admin] = $this->signedIn([Permission::MembersMembershipView, Permission::MembersReferralView]);

        $this->callOperation('GET', '/api/v1/memberships')->assertStatus(401)->assertJsonPath('error.code', 'noCredential');
        $this->callOperation('GET', '/api/v1/memberships', headers: $member)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('GET', '/api/v1/memberships?standing=excellent', headers: $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['standing']]]);
        $this->callOperation('GET', '/api/v1/memberships?sort=name', headers: $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['sort']]]);
        $this->callOperation('GET', '/api/v1/memberships?personId=x', headers: $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['personId']]]);
        $this->callOperation('GET', '/api/v1/memberships?cursor=madeUp', headers: $admin)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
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

    /**
     * A caller's headers with a fresh idempotency key, which assigning a membership is refused without.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @return array<string, string>
     */
    private function keyed(array $as): array
    {
        return [...$as, 'Idempotency-Key' => 'assign-'.$this->unknownId()->value];
    }
}
