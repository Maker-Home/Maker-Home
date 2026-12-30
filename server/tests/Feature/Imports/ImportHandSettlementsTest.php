<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Authorizer;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\People\ContactDetailsOwnership;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunState;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Imports\ImportRuns;
use App\Services\Memberships\MembershipStatusService;
use App\Support\Api\Caller;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/** What an admin settles by hand of what a run left, through the whole API layer (MIG-3, MIG-25, MIG-29, SEC-14). */
final class ImportHandSettlementsTest extends ImportsTestCase
{
    public function test_a_link_by_hand_through_the_real_permission_function_is_the_admins_and_the_next_runs_follow_it(): void
    {
        $source = $this->source();
        [$admin, $as] = $this->realAdmin();
        $person = $this->typedPerson('Old Sample');
        $signsIn = $this->signsInHere();
        $other = $this->people->person();
        $this->held->hold(
            $source->name(),
            self::personRecord('w1', 'New Sample', [ImportFields::EMAIL => $this->emailOf($person)]),
            self::personRecord('w2', 'Brought Sample', [ImportFields::EMAIL => $this->emailOf($this->typedPerson('Third Sample'))]),
            self::personRecord('w3', 'Other Sample'),
        );
        $run = $this->importFrom($source);
        $lines = $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200);
        $lines->assertJsonPath('items.0.sourceReference', 'w1')->assertJsonPath('items.0.linkable', true);
        $refreshed = $this->stored(Person::class)->whereKey($this->link($source, 'w3')->localId())->sole();
        $this->importFrom($source, false, $refreshed);

        $linked = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'w1'], $as);

        $linked->assertStatus(201)->assertJsonPath('personId', $person->public_id);
        $entry = DB::table('audit_entries')->where('record_type', 'importLink')->where('record_public_id', (string) $linked->json('id'))->where('action', 'created')->sole();
        $this->assertSame([$admin->public_id, 'linkImportedRecord'], [$entry->actor_person_id, $entry->operation_id], 'The entry names the admin who linked it.');
        $this->assertStringContainsString($person->public_id, (string) $entry->changes, 'And the person the record is linked to.');
        $this->callOperation('POST', '/api/v1/people/'.$signsIn->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'w2'], $as)->assertStatus(201);
        $merged = $this->people->person();
        $this->actors->actingAs(FakeActorContext::person(), fn (): Person|Refusal => DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($other, $merged)));
        $this->callOperation('POST', '/api/v1/people/'.$merged->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'w2'], $as)->assertStatus(404);

        $this->importFrom($source);
        $again = $this->importFrom($source);

        $this->assertSame('New Sample', $this->stored(Person::class)->whereKey($person->id)->sole()->display_name, 'The next run brings the linked person\'s name.');
        $this->assertSame($signsIn->display_name, $this->stored(Person::class)->whereKey($signsIn->id)->sole()->display_name, 'One who signs in keeps their own.');
        $this->assertSame($person->id, $this->link($source, 'w1')->person_id, 'A second run does not undo the link.');
        $this->assertSame([0, 0], [$again->madeCount, $again->unplacedCount]);
    }

    public function test_a_link_by_hand_brings_every_detail_the_household_and_the_membership_and_leaves_one_who_signs_in_their_own(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $records = $this->app->make(PersonRepository::class);
        $shared = 'shared-'.$this->tail().'@example.org';
        $records->create(new NewPerson(legalName: 'First Holder', email: $shared));
        $records->create(new NewPerson(legalName: 'Second Holder', email: $shared));
        $third = $this->typedPerson('Third Sample');
        $signsIn = $this->signsInHere();
        $signInAddress = $this->emailOf($signsIn);
        $signInPhone = $records->getPhone($signsIn)?->value;
        $born = $this->day(-12000);
        $this->held->hold(
            $source->name(),
            self::personRecord('k1', 'Linked Sample', [ImportFields::EMAIL => $shared, ImportFields::PHONE => '+1 555 0100 0042', ImportFields::DATE_OF_BIRTH => $born, ImportFields::HOUSEHOLD_REFERENCE => 'hk', ImportFields::HOUSEHOLD_PAYER => true]),
            self::personRecord('k2', 'Signs In Sample', [ImportFields::EMAIL => $shared, ImportFields::PHONE => '+1 555 0100 0043']),
            self::membershipRecord('k1:one', 'k1', 'one', $this->day(-30), $this->day(30)),
        );
        $first = $this->importFrom($source);
        $this->assertSame(2, count(array_filter($this->notPlacedOf($first), static fn (UnplacedEntry $line): bool => $line->type === 'people')), 'An address two people hold matches nobody.');

        $this->permissions->authorize($adminId, $third->public_id, $signsIn->public_id);
        foreach ([[$third, 'k1'], [$signsIn, 'k2']] as [$person, $reference]) {
            $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => $reference], $as)->assertStatus(201);
        }
        $this->importFrom($source);

        $linked = $this->stored(Person::class)->whereKey($third->id)->sole();
        $this->assertSame(['Linked Sample', $born, $shared, '+1 555 0100 0042'], [$linked->display_name, $linked->date_of_birth, $this->emailOf($linked), $records->getPhone($linked)?->value], 'The run overwrites the details of the person linked by hand.');
        $this->assertTrue($this->app->make(ContactDetailsOwnership::class)->isManagedExternally($linked), 'And puts the source in charge of them.');
        $household = $this->app->make(HouseholdRepository::class)->findForPerson($linked);
        $this->assertNotNull($household);
        $this->assertSame([$household->id, $linked->id], [$this->link($source, 'hk', ImportLinkType::Household)->localId(), $household->payer_person_id]);
        $membership = $this->stored(Membership::class)->whereKey($this->link($source, 'k1:one', ImportLinkType::Membership)->localId())->sole();
        $this->assertSame([$linked->id, [[$this->day(-30), $this->day(30)]]], [$membership->person_id, $this->spansOf($membership)]);
        $kept = $this->stored(Person::class)->whereKey($signsIn->id)->sole();
        $this->assertSame([$signsIn->display_name, $signInAddress, $signInPhone], [$kept->display_name, $this->emailOf($kept), $records->getPhone($kept)?->value], 'One who signs in keeps their own name, address and phone.');
    }

    public function test_a_link_undone_leaves_the_details_and_the_record_waits_to_be_linked_again(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        [, $stranger] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate]);
        $this->held->hold($source->name(), self::personRecord('u1', 'Undone Sample'));
        $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->link($source, 'u1')->localId())->sole();
        $right = $this->people->person();
        $this->permissions->authorize($adminId, $person->public_id, $right->public_id);
        $path = '/api/v1/people/'.$person->public_id.'/importLinks/'.$source->id->value;

        $this->callOperation('DELETE', $path, headers: $stranger)->assertStatus(403);
        $this->callOperation('DELETE', $path.'?force=1', headers: $as)->assertStatus(400);
        $undone = $this->callOperation('DELETE', $path, headers: $as);

        $undone->assertStatus(200)->assertJsonPath('personId', $person->public_id)->assertJsonPath('sourceReferences', ['u1'])
            ->assertJsonPath('membershipIds', [])->assertJsonPath('householdId', null);
        $this->assertSame('no-store', $undone->headers->get('Cache-Control'));
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'u1')->sole();
        $this->assertSame(ImportLinkEnd::Undone, $link->end_type);
        $this->assertSame('Undone Sample', $this->stored(Person::class)->whereKey($person->id)->sole()->display_name, 'The details stay as they stand.');
        $this->assertFalse($this->app->make(ContactDetailsOwnership::class)->isManagedExternally($person), 'The source is in charge of them no more.');
        $this->callOperation('DELETE', $path, headers: $as)->assertStatus(404);
        $next = $this->importFrom($source);
        $this->assertSame([0, 1], [$next->madeCount, $next->unplacedCount], 'The record matches nobody and makes nobody.');
        $this->callOperation('GET', '/api/v1/importRuns/'.$next->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.linkable', true)->assertJsonPath('items.0.reason', 'Their link to a person here was undone, so they match nobody.')->assertJsonPath('items.0.step', 'Link their record to a person here');
        $this->callOperation('POST', '/api/v1/people/'.$right->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'u1'], $as)->assertStatus(201);
        $this->assertSame([$right->id, null], [$this->link($source, 'u1')->person_id, $this->link($source, 'u1')->end_type], 'Its one row now leads to the right person.');
    }

    public function test_an_undone_link_takes_its_records_membership_with_it_and_the_right_person_gets_one_when_linked_again(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold(
            $source->name(),
            self::personRecord('x1', 'Mistaken Sample', [ImportFields::HOUSEHOLD_REFERENCE => 'hx', ImportFields::HOUSEHOLD_PAYER => true]),
            self::membershipRecord('x1:one', 'x1', 'one', $this->day(-30), $this->day(30)),
        );
        $this->importFrom($source);
        $wrong = $this->stored(Person::class)->whereKey($this->link($source, 'x1')->localId())->sole();
        $wrongMembership = $this->stored(Membership::class)->whereKey($this->link($source, 'x1:one', ImportLinkType::Membership)->localId())->sole();
        $household = $this->app->make(HouseholdRepository::class)->findForPerson($wrong);
        $this->assertNotNull($household);
        $right = $this->people->person();
        $this->permissions->authorize($adminId, $wrong->public_id, $right->public_id);

        $undone = $this->callOperation('DELETE', '/api/v1/people/'.$wrong->public_id.'/importLinks/'.$source->id->value, headers: $as);

        $undone->assertStatus(200)->assertJsonPath('sourceReferences', ['x1'])->assertJsonPath('membershipIds', [$wrongMembership->public_id])->assertJsonPath('householdId', $household->public_id);
        $this->assertSame(ImportLinkEnd::Undone, $this->link($source, 'x1:one', ImportLinkType::Membership)->end_type, 'The record\'s membership link ends with its person\'s.');
        $spans = $this->spansOf($wrongMembership);
        $between = $this->importFrom($source);
        $this->assertContains(['memberships', 'x1:one', 'The person who holds this membership is not placed.'], array_map(static fn (UnplacedEntry $line): array => [$line->type, $line->sourceReference, $line->reason], $this->notPlacedOf($between)));
        $this->assertSame($spans, $this->spansOf($wrongMembership), 'Nothing is written to the wrong person\'s membership.');
        $this->assertContains(['households here that the source no longer gives', 0, 0], $this->comparison($between), 'The household its record still names is not gone.');
        $this->assertSame([], array_values(array_filter($this->differencesOf($between), static fn (array $line): bool => $line[0] === 'households' && str_starts_with($line[2], 'The source no longer gives this household'))));

        $this->callOperation('POST', '/api/v1/people/'.$right->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'x1'], $as)->assertStatus(201);
        $memberships = $this->rows('memberships');
        $this->importFrom($source);
        $placed = $this->rows('memberships') - $memberships;
        $again = $this->importFrom($source);

        $link = $this->link($source, 'x1:one', ImportLinkType::Membership);
        $rightMembership = $this->stored(Membership::class)->whereKey($link->localId())->sole();
        $this->assertSame([$right->id, null, 'x1'], [$rightMembership->person_id, $link->end_type, $link->person_reference], 'The right person holds the membership the record leads to.');
        $this->assertSame([[$this->day(-30), $this->day(30)]], $this->spansOf($rightMembership));
        $this->assertSame($spans, $this->spansOf($wrongMembership), 'The wrong person\'s membership is left as it was, for an admin to settle.');
        $this->assertSame([1, 0], [$placed, $again->madeCount], 'Placed once, as a new one, and then unchanged.');
        $this->assertSame($rightMembership->id, $this->link($source, 'x1:one', ImportLinkType::Membership)->localId());
    }

    public function test_an_undone_link_takes_the_wrong_member_out_of_the_household_the_source_brought_and_the_right_one_takes_the_place(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        $this->mapPlans($source, ['fam' => $this->memberships->plan(3)]);
        $this->held->hold(
            $source->name(),
            self::personRecord('y0', 'Paying Sample', [ImportFields::HOUSEHOLD_REFERENCE => 'hy', ImportFields::HOUSEHOLD_PAYER => true]),
            self::personRecord('y1', 'Mistaken Sample', [ImportFields::HOUSEHOLD_REFERENCE => 'hy', ImportFields::HOUSEHOLD_PAYER => false]),
            self::membershipRecord('y0:fam', 'y0', 'fam', $this->day(-30), $this->day(30)),
            self::membershipRecord('y1:fam', 'y1', 'fam', $this->day(-30), $this->day(30)),
        );
        $this->importFrom($source);
        $payer = $this->stored(Person::class)->whereKey($this->link($source, 'y0')->localId())->sole();
        $wrong = $this->stored(Person::class)->whereKey($this->link($source, 'y1')->localId())->sole();
        $households = $this->app->make(HouseholdRepository::class);
        $statuses = $this->app->make(MembershipStatusService::class);
        $household = $households->findForPerson($wrong);
        $this->assertNotNull($household);
        $this->assertNotNull($statuses->getStatusOnDate($wrong, $this->day(1))->membership);
        $right = $this->people->person();
        $this->permissions->authorize($adminId, $wrong->public_id, $right->public_id);

        $undone = $this->callOperation('DELETE', '/api/v1/people/'.$wrong->public_id.'/importLinks/'.$source->id->value, headers: $as);

        $undone->assertStatus(200)->assertJsonPath('leftHouseholdId', $household->public_id)->assertJsonPath('householdId', null);
        $this->assertNull($households->findForPerson($wrong), 'The wrong person\'s place in the household the source brought is closed.');
        $this->assertNull($statuses->getStatusOnDate($wrong, $this->day(1))->membership, 'And tomorrow they stand through its membership no more.');
        $this->callOperation('POST', '/api/v1/people/'.$right->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'y1'], $as)->assertStatus(201);
        $this->importFrom($source);

        $this->assertSame($household->id, $households->findForPerson($right)?->id, 'The right person takes the place.');
        $this->assertSame($payer->id, $households->getPayer($household)->id);
        $this->assertNull($households->findForPerson($wrong));
        $this->assertNull($statuses->getStatusOnDate($wrong, $this->day(1))->membership);
        $this->assertSame($this->link($source, 'y0:fam', ImportLinkType::Membership)->localId(), $statuses->getStatusOnDate($right, $this->day(1))->membership?->id);
    }

    public function test_an_undone_payers_link_leaves_them_paying_until_the_next_run_gives_the_household_to_the_right_person_and_takes_them_out(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        $this->mapPlans($source, ['fam' => $this->memberships->plan(3)]);
        $this->held->hold(
            $source->name(),
            self::personRecord('z1', 'Mistaken Sample', [ImportFields::HOUSEHOLD_REFERENCE => 'hz', ImportFields::HOUSEHOLD_PAYER => true]),
            self::personRecord('z2', 'Member Sample', [ImportFields::HOUSEHOLD_REFERENCE => 'hz', ImportFields::HOUSEHOLD_PAYER => false]),
            self::membershipRecord('z1:fam', 'z1', 'fam', $this->day(-30), $this->day(30)),
            self::membershipRecord('z2:fam', 'z2', 'fam', $this->day(-30), $this->day(30)),
        );
        $this->importFrom($source);
        $wrong = $this->stored(Person::class)->whereKey($this->link($source, 'z1')->localId())->sole();
        $member = $this->stored(Person::class)->whereKey($this->link($source, 'z2')->localId())->sole();
        $shared = $this->link($source, 'z1:fam', ImportLinkType::Membership)->localId();
        $households = $this->app->make(HouseholdRepository::class);
        $statuses = $this->app->make(MembershipStatusService::class);
        $household = $households->findForPerson($wrong);
        $this->assertNotNull($household);
        $right = $this->people->person();
        $this->permissions->authorize($adminId, $wrong->public_id, $right->public_id);

        $undone = $this->callOperation('DELETE', '/api/v1/people/'.$wrong->public_id.'/importLinks/'.$source->id->value, headers: $as);

        $undone->assertStatus(200)->assertJsonPath('householdId', $household->public_id)->assertJsonPath('leftHouseholdId', null);
        $this->assertSame($wrong->id, $households->getPayer($household)->id, 'The payer stays until someone else pays for it.');
        $this->callOperation('POST', '/api/v1/people/'.$right->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'z1'], $as)->assertStatus(201);
        $this->importFrom($source);

        $this->assertSame([$household->id, $right->id], [$households->findForPerson($right)?->id, $households->findForPerson($right)?->payer_person_id], 'The run gives the household to the right person.');
        $this->assertNull($households->findForPerson($wrong), 'And takes out the payer it replaced, whom no record leads to.');
        $this->assertNull($statuses->getStatusOnDate($wrong, $this->day(1))->membership, 'Tomorrow they stand through its membership no more.');
        $this->assertSame([$shared, $shared], [$statuses->getStatusOnDate($right, $this->day(1))->membership?->id, $statuses->getStatusOnDate($member, $this->day(1))->membership?->id]);
    }

    public function test_a_person_merged_from_two_records_unlinked_takes_both_records_back(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunView]);
        $this->held->hold($source->name(), self::personRecord('d1', 'Double Sample'), self::personRecord('d2', 'Double Other'));
        $this->importFrom($source);
        $kept = $this->stored(Person::class)->whereKey($this->link($source, 'd1')->localId())->sole();
        $merged = $this->stored(Person::class)->whereKey($this->link($source, 'd2')->localId())->sole();
        $this->actors->actingAs(FakeActorContext::person(), fn (): Person|Refusal => DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $merged)));
        $this->permissions->authorize($adminId, $kept->public_id);
        $this->callOperation('DELETE', '/api/v1/people/'.$kept->public_id.'/importLinks/'.$source->id->value, headers: $as)->assertStatus(200)->assertJsonPath('sourceReferences', ['d1', 'd2']);

        $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'd1'], $as)->assertStatus(201);
        $second = $this->callOperation('POST', '/api/v1/people/'.$kept->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'd2'], $as);

        $second->assertStatus(201);
        $this->assertSame([$kept->id, $kept->id], [$this->link($source, 'd1')->person_id, $this->link($source, 'd2')->person_id]);
        $next = $this->importFrom($source);
        $this->assertSame([0, 0], [$next->madeCount, $next->unplacedCount], 'Neither record waits to be placed any more.');
    }

    public function test_a_persons_own_refresh_is_read_back_and_another_persons_run_is_not_found(): void
    {
        $source = $this->source();
        [$refresherId, $as] = $this->signedIn([Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        $this->held->hold($source->name(), self::personRecord('r1', 'Refreshed Sample'), self::personRecord('r2', 'Other Sample'));
        $whole = $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->link($source, 'r1')->localId())->sole();
        $other = $this->stored(Person::class)->whereKey($this->link($source, 'r2')->localId())->sole();
        $this->permissions->authorize($refresherId, $person->public_id, $other->public_id);
        $refresh = $this->importFrom($source, false, $person);

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/importRefreshes/'.$refresh->publicId->value, headers: $as);

        $read->assertStatus(200)->assertJsonPath('id', $refresh->publicId->value)->assertJsonPath('state', 'finished');
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->callOperation('GET', '/api/v1/people/'.$other->public_id.'/importRefreshes/'.$refresh->publicId->value, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/importRefreshes/'.$whole->publicId->value, headers: $as)->assertStatus(404);
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/importRefreshes/'.$refresh->publicId->value.'?x=1', headers: $as)->assertStatus(400);
    }

    public function test_a_refresh_counts_by_type_alone_and_names_no_plan_or_standing_of_its_person(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportRunView]);
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('v1', 'Viewed Sample'), self::membershipRecord('v1:one', 'v1', 'one', $this->day(-30), $this->day(30), 'good'));
        $whole = $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->link($source, 'v1')->localId())->sole();

        $refresh = $this->importFrom($source, false, $person);

        $measures = array_column((array) $this->callOperation('GET', '/api/v1/importRuns/'.$refresh->publicId->value.'?include=comparison', headers: $as)->assertStatus(200)->json('included.comparison.items'), 'measure');
        $this->assertSame(['people', 'households', 'memberships'], $measures, 'Counts by type, and no line by plan or by standing.');
        $wholeMeasures = array_column((array) $this->callOperation('GET', '/api/v1/importRuns/'.$whole->publicId->value.'/comparisonRows?limit=200', headers: $as)->assertStatus(200)->json('items'), 'measure');
        $this->assertContains("memberships on {$plan->name} that are good", $wholeMeasures, 'A whole run still counts by plan and standing.');
    }

    public function test_a_refresh_its_worker_left_reads_as_failed_and_nothing_is_written_by_the_read(): void
    {
        $source = $this->source();
        [$refresherId, $as] = $this->signedIn([Permission::MembersImportRefreshCreate, Permission::MembersImportRefreshView]);
        $this->held->hold($source->name(), self::personRecord('l1', 'Left Sample'));
        $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->link($source, 'l1')->localId())->sole();
        $this->permissions->authorize($refresherId, $person->public_id);
        $started = $this->runs()->start($source, false, $person, $refresherId);
        $this->assertInstanceOf(ImportRunRecord::class, $started);
        $this->assertNotNull($this->runs()->markRunning($started));

        $read = $this->callOperation('GET', '/api/v1/people/'.$person->public_id.'/importRefreshes/'.$started->publicId->value, headers: $as);

        $read->assertStatus(200)->assertJsonPath('state', 'failed')->assertJsonPath('failure', ImportRuns::STOPPED);
        $this->assertSame('running', DB::table('import_runs')->where('id', $started->id)->value('state'), 'The read wrote nothing.');
        $this->runs()->failStale((int) $source->recordId);
        $this->assertSame([ImportRunState::Failed, ImportRuns::STOPPED], [$this->reread($started)->state, $this->reread($started)->failure], 'It reads as the next start of its source records it.');
    }

    public function test_an_address_a_person_typed_and_confirmed_matches_nobody(): void
    {
        $source = $this->source();
        $person = $this->typedPerson('Confirmed Sample');
        $point = $this->app->make(PersonRepository::class)->getEmail($person);
        $this->assertNotNull($point);
        $this->actors->actingAs(FakeActorContext::person(), static fn (): bool => DB::transaction(static function () use ($point): bool {
            $point->confirmed_at = now()->toImmutable();

            return $point->save();
        }));
        $this->held->hold($source->name(), self::personRecord('c1', 'Confirmed Sample', [ImportFields::EMAIL => $this->emailOf($person)]));

        $run = $this->importFrom($source);

        $this->assertSame([1, 0], [$run->unplacedCount, $run->madeCount], 'A typed address shows only that its owner reads mail there.');
        $this->assertNull($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'c1')->first());
    }

    /**
     * A system admin made by the permissions part, calling with a token whose session proved a second
     * factor, so the real permission function answers for them.
     *
     * @return array{0: Person, 1: array<string, string>}
     */
    private function realAdmin(): array
    {
        $this->app->forgetInstance(Authorizer::class);
        $admin = $this->people->person();
        $this->actors->actingAs(FakeActorContext::person(), fn (): RoleGrant => DB::transaction(fn (): RoleGrant => $this->app->make(SystemAdmins::class)->grant($admin)));
        $token = $this->ids->next()->value;
        $this->callers->accept($token, $this->actors->actingAs(FakeActorContext::person(), fn (): Caller => $this->app->make(CallerFixture::class)->caller($admin, TokenScope::Everything)));

        return [$admin, ['Authorization' => 'Bearer '.$token]];
    }

    /**
     * A person whose email address they typed, never confirmed, so a record that gives it matches nobody.
     *
     * @param  string  $name  Their name.
     */
    private function typedPerson(string $name): Person
    {
        return $this->app->make(PersonRepository::class)->create(new NewPerson(legalName: $name, email: 'typed-'.$this->tail().'@example.org'));
    }

    /**
     * A person's email address.
     *
     * @param  Person  $person  The person.
     */
    private function emailOf(Person $person): string
    {
        return (string) $this->app->make(PersonRepository::class)->getEmail($person)?->value;
    }

    /**
     * A source's link of a type.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id.
     * @param  ImportLinkType  $type  The type.
     */
    private function link(InstalledPlugin $source, string $externalId, ImportLinkType $type = ImportLinkType::Person): ImportLink
    {
        return $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', $type->value)->where('source_reference', $externalId)->sole();
    }

    /**
     * Each span of a membership, oldest first, as its first day and the last paid day it reads now.
     *
     * @param  Membership  $membership  The membership.
     * @return list<array{0: string, 1: ?string}>
     */
    private function spansOf(Membership $membership): array
    {
        $memberships = $this->app->make(MembershipRepository::class);

        return array_values(array_map(static fn (MembershipPeriod $period): array => [$period->starts_on, $memberships->getPaidThrough($period)], $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->orderBy('id')->get()->all()));
    }
}
