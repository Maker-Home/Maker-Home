<?php

declare(strict_types=1);

namespace Tests\Feature\Memberships;

use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\SuspensionRepository;
use App\Enums\Catalogue\Permission;
use App\Models\Certifications\Certification;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use App\Services\Programs\Programs;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Database\Fixtures\ProgramFixture;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The operations on plans: createPlan and changePlan under the treasurer's permission, readPlan and listPlans under the
 * permission to view plans (MEM-2, MEM-3, MEM-8, PRM-2).
 */
final class PlanOperationsTest extends MembershipsTestCase
{
    public function test_a_plan_is_made_audited_and_answered_as_declared(): void
    {
        [$treasurer, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);

        $response = $this->callOperationFromRead('POST', '/api/v1/plans', $this->planBody('Plan made'), $as);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(['id', 'etag', 'name', 'price', 'term', 'peopleCovered', 'gracePeriodSeconds', 'needsApproval', 'publicCanBuy', 'description', 'createdAt', 'updatedAt', 'areas', 'hours', 'firstTermStartsAfterProgram'], array_keys((array) $response->json()));
        $response->assertJsonPath('name', 'Plan made')->assertJsonPath('price.amount', 2500)->assertJsonPath('price.currency', 'USD')
            ->assertJsonPath('term', 'monthly')->assertJsonPath('peopleCovered', 1)->assertJsonPath('gracePeriodSeconds', 1209600)
            ->assertJsonPath('needsApproval', false)->assertJsonPath('publicCanBuy', true)->assertJsonPath('description', null);
        $id = (string) $response->json('id');
        $entry = DB::table('audit_entries')->where('record_type', 'plan')->where('record_public_id', $id)->sole();
        $this->assertSame(['created', $treasurer->public_id, 'createPlan'], [$entry->action, $entry->actor_person_id, $entry->operation_id]);
    }

    public function test_an_undeclared_field_a_missing_field_and_a_number_sent_as_text_are_refused(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $before = DB::table('plans')->count();

        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Extra'), 'grants' => 'door'], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['grants']]]);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Extra'), 'price' => ['amount' => 1, 'currency' => 'USD', 'tax' => 0]], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['price.tax']]]);
        $body = $this->planBody('Missing');
        unset($body['term']);
        $this->callOperationFromRead('POST', '/api/v1/plans', $body, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['term']]]);
        $body = $this->planBody('No approval rule');
        unset($body['needsApproval']);
        $this->callOperationFromRead('POST', '/api/v1/plans', $body, $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['needsApproval']]]);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Text flag'), 'needsApproval' => 'false'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['needsApproval']]]);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Text'), 'peopleCovered' => '2'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['peopleCovered']]]);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Lower'), 'price' => ['amount' => 1, 'currency' => 'usd']], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['price.currency']]]);
        $this->assertSame($before, DB::table('plans')->count());
    }

    public function test_a_plan_is_read_and_an_unknown_id_is_not_found(): void
    {
        $plan = $this->fixture->plan(3);
        [, $as] = $this->signedIn([Permission::MembersPlanView]);

        $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id, headers: $as)->assertStatus(200)
            ->assertJsonPath('id', $plan->public_id)->assertJsonPath('peopleCovered', 3)->assertJsonPath('name', $plan->name);
        $unknown = $this->callOperation('GET', '/api/v1/plans/'.$this->unknownId()->value, headers: $as);
        $unknown->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->assertSame($unknown->getContent(), $this->callOperation('GET', '/api/v1/plans/notAnId', headers: $as)->assertStatus(404)->getContent());
        $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id.'?detail=all', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['detail']]]);
    }

    public function test_a_change_changes_only_what_it_sends_and_is_audited(): void
    {
        $plan = $this->fixture->plan();
        [$treasurer, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);

        $response = $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => 3000, 'currency' => 'USD'], 'publicCanBuy' => false], $as);

        $response->assertStatus(200)->assertJsonPath('price.amount', 3000)->assertJsonPath('publicCanBuy', false)
            ->assertJsonPath('name', $plan->name)->assertJsonPath('gracePeriodSeconds', $plan->grace_period_seconds)->assertJsonPath('term', 'monthly');
        $stored = $this->stored(Plan::class)->whereKey($plan->id)->firstOrFail();
        $this->assertSame([3000, false, $plan->name], [$stored->price_amount, $stored->public_can_buy, $stored->name]);
        $entry = DB::table('audit_entries')->where('record_type', 'plan')->where('record_public_id', $plan->public_id)->where('action', 'updated')->sole();
        $this->assertSame([$treasurer->public_id, 'changePlan'], [$entry->actor_person_id, $entry->operation_id]);
    }

    public function test_a_price_below_nothing_is_refused_when_a_plan_is_made_and_when_it_is_changed(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $before = DB::table('plans')->count();

        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Negative'), 'price' => ['amount' => -2500, 'currency' => 'USD']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['price']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => -1, 'currency' => 'USD']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['price']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => 0, 'currency' => 'USD']], $as)->assertStatus(200)->assertJsonPath('price.amount', 0);

        $this->assertSame($before, DB::table('plans')->count());
        $this->expectException(QueryException::class);
        $stored = $this->stored(Plan::class)->whereKey($plan->id)->firstOrFail();
        $stored->price_amount = -1;
        DB::transaction(static fn (): bool => $stored->save());
    }

    public function test_a_price_in_another_currency_than_the_organizations_is_refused_when_a_plan_is_made_and_when_it_is_changed(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $name = 'Other money '.$this->ids->next()->value;

        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody($name), 'price' => ['amount' => 2500, 'currency' => 'EUR']], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['price']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => 2500, 'currency' => 'EUR']], $as)
            ->assertStatus(422)->assertJsonPath('error.code', 'currencyRefused')->assertJsonStructure(['error' => ['fields' => ['price']]]);

        $this->assertFalse($this->stored(Plan::class)->where('name', $name)->exists(), 'No plan is made.');
        $stored = $this->stored(Plan::class)->whereKey($plan->id)->firstOrFail();
        $this->assertSame([$plan->price_amount, $plan->price_currency], [$stored->price_amount, $stored->price_currency], 'The plan keeps its price.');
    }

    public function test_a_price_above_the_largest_amount_is_refused_when_a_plan_is_made_and_when_it_is_changed(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $before = DB::table('plans')->count();

        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Too dear'), 'price' => ['amount' => Money::LARGEST + 1, 'currency' => 'USD']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['price.amount']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => Money::LARGEST + 1, 'currency' => 'USD']], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['price.amount']]]);
        $this->assertSame($before, DB::table('plans')->count());

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => Money::LARGEST, 'currency' => 'USD']], $as)->assertStatus(200)->assertJsonPath('price.amount', Money::LARGEST);
    }

    public function test_whether_a_plan_needs_approval_is_changed_by_itself(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['needsApproval' => true], $as)->assertStatus(200)
            ->assertJsonPath('needsApproval', true)->assertJsonPath('price.amount', $plan->price_amount);

        $this->assertTrue($this->stored(Plan::class)->whereKey($plan->id)->firstOrFail()->needs_approval);
    }

    public function test_a_description_is_kept_with_its_line_breaks_changed_by_itself_and_cleared(): void
    {
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $text = "One adult.\nEvery day the space is open.";

        $made = $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Described'), 'description' => $text], $as)->assertStatus(201)->assertJsonPath('description', $text);
        $id = (string) $made->json('id');
        $this->assertSame($text, DB::table('plans')->where('public_id', $id)->value('description'));
        $this->callOperation('GET', '/api/v1/plans/'.$id, headers: $as)->assertStatus(200)->assertJsonPath('description', $text);

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$id, ['name' => 'Described again'], $as)->assertStatus(200)->assertJsonPath('description', $text);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$id, ['description' => 'Two adults.'], $as)->assertStatus(200)
            ->assertJsonPath('description', 'Two adults.')->assertJsonPath('name', 'Described again');
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$id, ['description' => null], $as)->assertStatus(200)->assertJsonPath('description', null);
        $this->assertNull(DB::table('plans')->where('public_id', $id)->value('description'));
    }

    public function test_a_description_too_long_blank_or_with_a_control_character_is_refused(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        $before = DB::table('plans')->count();

        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Too long'), 'description' => str_repeat('a', 2001)], $as)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['description']]]);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Bell'), 'description' => "A\x07"], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['description']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['description' => 12], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['description']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['description' => "  \n "], $as)
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['description']]]);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Longest'), 'description' => str_repeat('a', 2000)], $as)->assertStatus(201);

        $this->assertSame($before + 1, DB::table('plans')->count());
        $this->assertNull(DB::table('plans')->where('id', $plan->id)->value('description'));
    }

    public function test_a_plan_is_not_made_to_cover_fewer_people_than_a_household_a_membership_on_it_covers(): void
    {
        ['membership' => $family] = $this->fixture->family();
        $plan = $this->stored(Plan::class)->whereKey($family->plan_id)->firstOrFail();
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['peopleCovered' => 2], $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn')->assertJsonStructure(['error' => ['fields' => ['peopleCovered']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['peopleCovered' => 1], $as)->assertStatus(409);
        $this->assertSame(4, $this->stored(Plan::class)->whereKey($plan->id)->firstOrFail()->people_covered);

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['peopleCovered' => 3], $as)->assertStatus(200)->assertJsonPath('peopleCovered', 3);
    }

    public function test_a_family_membership_that_has_ended_holds_its_plan_to_no_size_while_its_holder_is_suspended(): void
    {
        [$admin] = $this->signedIn();
        ['payer' => $payer] = $this->people->household();
        $plan = $this->fixture->plan(4);
        $assigned = $this->app->make(MembershipRepository::class)->assign($payer, $plan, 'Sponsored.', null, ActedBy::person($admin));
        $this->assertInstanceOf(Membership::class, $assigned);
        $this->assertInstanceOf(Membership::class, DB::transaction(fn (): mixed => $this->app->make(MembershipRepository::class)->end($assigned, null, 'Ended.', ActedBy::person($admin))));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SuspensionRepository::class)->suspend($payer, 'For the test.', ActedBy::person($admin)));
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['peopleCovered' => 2], $as)->assertStatus(200)->assertJsonPath('peopleCovered', 2);
    }

    public function test_a_change_that_sends_nothing_or_half_a_price_or_an_unknown_field_is_refused_and_an_unknown_plan_is_not_found(): void
    {
        $plan = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit]);
        [, $viewer] = $this->signedIn([Permission::MembersPlanView]);

        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, [], $as)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['price' => ['amount' => 10]], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['price.currency']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['colour' => 'blue'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['colour']]]);
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$this->unknownId()->value, ['name' => 'Gone'], $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperationFromRead('PATCH', '/api/v1/plans/'.$plan->public_id, ['name' => 'Not yours'], $viewer)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->assertSame(0, DB::table('audit_entries')->where('record_type', 'plan')->where('record_public_id', $plan->public_id)->where('action', 'updated')->count());
    }

    public function test_the_plans_are_listed_a_page_at_a_time_oldest_first(): void
    {
        $first = $this->fixture->plan();
        $second = $this->fixture->plan();
        [, $as] = $this->signedIn([Permission::MembersPlanView]);
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/plans?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $this->assertSame(['items', 'nextCursor', 'previousCursor'], array_keys((array) $page->json()));
            $ids = [...$ids, ...array_column((array) $page->json('items'), 'id')];
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        $this->assertLessThan(array_search($second->public_id, $ids, true), array_search($first->public_id, $ids, true));
        $one = $this->callOperation('GET', '/api/v1/plans?limit=1', headers: $as)->assertStatus(200);
        $this->assertCount(1, (array) $one->json('items'));
        $this->assertIsString($one->json('nextCursor'));
        $this->assertNull($one->json('previousCursor'));
        $later = $this->callOperation('GET', '/api/v1/plans?limit=1&cursor='.urlencode((string) $one->json('nextCursor')), headers: $as)->assertStatus(200);
        $this->assertIsString($later->json('previousCursor'));
        $this->callOperation('GET', '/api/v1/plans?cursor=madeUp', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['cursor']]]);
        $this->callOperation('GET', '/api/v1/plans?name=x', headers: $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['name']]]);
    }

    public function test_a_plan_names_the_program_its_first_term_starts_after_keeps_it_when_retired_and_refuses_one_that_cannot_be_completed(): void
    {
        [$program] = $this->programGranting(true);
        [$empty] = $this->programGranting(false);
        [, $as] = $this->signedIn([Permission::MembersPlanCreate, Permission::MembersPlanEdit, Permission::EventsProgramView]);
        [, $viewer] = $this->signedIn([Permission::MembersPlanView, Permission::EventsProgramView]);

        $made = $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Plan after a program'), 'firstTermStartsAfterProgramId' => $program->public_id], $as)->assertStatus(201)
            ->assertJsonPath('firstTermStartsAfterProgram.id', $program->public_id)->assertJsonPath('firstTermStartsAfterProgram.name', $program->name);
        $path = '/api/v1/plans/'.$made->json('id');
        $stored = $this->stored(Plan::class)->where('public_id', $made->json('id'))->sole();
        $this->assertSame($program->id, $stored->first_term_program_id);
        $this->callOperationFromRead('PATCH', $path, ['firstTermStartsAfterProgramId' => $empty->public_id], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'programGrantsNothing')->assertJsonPath('error.fields.firstTermStartsAfterProgramId', 'The program grants no certification.');
        $this->callOperationFromRead('PATCH', $path, ['firstTermStartsAfterProgramId' => $program->public_id], $viewer)->assertStatus(403)->assertJsonPath('error.permission', Permission::MembersPlanEdit->value);

        $this->app->make(Programs::class)->retire($program);
        $this->callOperationFromRead('PATCH', $path, ['firstTermStartsAfterProgramId' => $program->public_id, 'name' => 'Plan after a retired program'], $as)->assertStatus(200)
            ->assertJsonPath('firstTermStartsAfterProgram.id', $program->public_id);
        $this->callOperationFromRead('POST', '/api/v1/plans', [...$this->planBody('Plan refused'), 'firstTermStartsAfterProgramId' => $program->public_id], $as)->assertStatus(422)
            ->assertJsonPath('error.code', 'unknownReference')->assertJsonPath('error.fields.firstTermStartsAfterProgramId', fn (mixed $words): bool => is_string($words));
        $this->callOperationFromRead('PATCH', $path, ['firstTermStartsAfterProgramId' => null], $as)->assertStatus(200)->assertJsonPath('firstTermStartsAfterProgram', null);
        $entries = DB::table('audit_entries')->where('record_type', 'plan')->where('record_public_id', $made->json('id'))->where('action', 'updated')->count();
        $this->assertSame(2, $entries, 'Each change is a line of the trail.');
    }

    /**
     * A program, granting a certification or none.
     *
     * @param  bool  $grants  Whether it grants a certification.
     * @return array{0: Program}
     */
    private function programGranting(bool $grants): array
    {
        $program = $this->app->make(ProgramFixture::class)->forMembers(stem: 'Sample orientation');
        if ($grants) {
            $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->create(new CertificationDetails('Sample orientation '.$this->ids->next()->value, '', null, null, 30, 30, [], $program, null)));
        }

        return [$program];
    }

    /**
     * The body of a plan to make.
     *
     * @param  string  $name  Its name.
     * @return array<string, mixed>
     */
    private function planBody(string $name): array
    {
        return [
            'name' => $name,
            'price' => ['amount' => 2500, 'currency' => 'USD'],
            'term' => 'monthly',
            'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600,
            'needsApproval' => false,
            'publicCanBuy' => true,
        ];
    }
}
