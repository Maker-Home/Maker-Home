<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\ImportedRecord;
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
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Imports\ImportEngine;
use App\Services\Imports\ImportRuns;
use App\Services\Memberships\MembershipDays;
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
use Illuminate\Testing\TestResponse;
use Tests\Support\FakeActorContext;

/**
 * What an admin settles by hand of what a run left (MIG-3, MIG-25, MIG-29, R90, R117,
 * R229, R242, R251 to R253), through the whole API layer: a record that matched nobody is linked, through
 * the real permission function, after another person was refused; what the link then does on the next
 * runs, to a person who signs in and to one who does not; a link undone; a record the source no longer
 * gives settled, with a membership's spans ended; a person's own refresh read back; and that an address a
 * person typed and confirmed matches nobody.
 */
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
        $lines->assertJsonPath('items.0.sourceReference', 'w1')->assertJsonPath('items.0.linkable', true)->assertJsonPath('items.0.gone', false);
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
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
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
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
        [, $stranger] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord]);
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
            ->assertJsonPath('items.0.linkable', true)->assertJsonPath('items.0.reason', 'Its link to a person here was undone manually, so it matches nobody and waits to be linked manually again.');
        $this->callOperation('POST', '/api/v1/people/'.$right->public_id.'/importLinks', ['pluginId' => $source->id->value, 'sourceReference' => 'u1'], $as)->assertStatus(201);
        $this->assertSame([$right->id, null], [$this->link($source, 'u1')->person_id, $this->link($source, 'u1')->end_type], 'Its one row now leads to the right person.');
    }

    public function test_an_undone_link_takes_its_records_membership_with_it_and_the_right_person_gets_one_when_linked_again(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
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
        $this->assertContains(['memberships', 'x1:one', 'The person who holds it is not placed.'], array_map(static fn (UnplacedEntry $line): array => [$line->type, $line->sourceReference, $line->reason], $this->notPlacedOf($between)));
        $this->assertSame($spans, $this->spansOf($wrongMembership), 'Nothing is written to the wrong person\'s membership.');
        $this->assertContains(['households here that the source no longer gives', 0, 0], $this->comparison($between), 'The household its record still names is not gone.');
        $this->assertSame([], array_values(array_filter($this->goneOf($between), static fn (array $line): bool => $line[0] === 'households')));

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
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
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
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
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
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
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

    public function test_a_gone_record_whose_link_was_undone_is_not_settled_and_says_how_its_link_ended(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
        $this->held->hold($source->name(), self::personRecord('o1', 'Gone Sample'));
        $this->importFrom($source);
        $person = $this->stored(Person::class)->whereKey($this->link($source, 'o1')->localId())->sole();
        $this->held->clear($source->name());
        $run = $this->importFrom($source);
        $this->permissions->authorize($adminId, $person->public_id);

        $this->callOperation('DELETE', '/api/v1/people/'.$person->public_id.'/importLinks/'.$source->id->value, headers: $as)->assertStatus(200);

        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)
            ->assertJsonPath('items.0.sourceReference', 'o1')->assertJsonPath('items.0.gone', true)
            ->assertJsonPath('items.0.settled', false)->assertJsonPath('items.0.linkEnd', 'undone');
    }

    public function test_a_record_the_source_no_longer_gives_is_settled_and_a_membership_ended_on_the_day_given(): void
    {
        $source = $this->source();
        [, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('s1', 'Settled Sample'), self::membershipRecord('s1:one', 's1', 'one', $this->day(-30), $this->day(30)));
        $this->importFrom($source);
        $membership = $this->link($source, 's1:one', ImportLinkType::Membership);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('s1', 'Settled Sample'));
        $run = $this->importFrom($source);
        $this->assertSame('memberships 0 1', $this->goneLine($run, 'memberships here that the source no longer gives'), $this->dump($run));
        $body = ['pluginId' => $source->id->value, 'type' => 'memberships', 'sourceReference' => 's1:one', 'endsOn' => $this->day(-1)];

        $this->callOperation('POST', '/api/v1/importRuns/settleGoneRecord', [...$body, 'reason' => 'x'], $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('POST', '/api/v1/importRuns/settleGoneRecord', [...$body, 'type' => 'people', 'sourceReference' => 's1'], $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $settled = $this->callOperation('POST', '/api/v1/importRuns/settleGoneRecord', $body, $as);

        $settled->assertStatus(204);
        $this->assertSame('no-store', $settled->headers->get('Cache-Control'));
        $this->assertSame(ImportLinkEnd::Settled, $this->stored(ImportLink::class)->whereKey($membership->id)->sole()->end_type);
        $spans = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->localId())->get();
        $this->assertSame([$this->day(-1)], array_values(array_map(fn (MembershipPeriod $period): ?string => $this->app->make(MembershipRepository::class)->getPaidThrough($period), $spans->all())));
        $this->callOperation('POST', '/api/v1/importRuns/settleGoneRecord', $body, $as)->assertStatus(422)->assertJsonPath('error.code', 'unknownReference');
        $this->callOperation('GET', '/api/v1/importRuns/'.$run->publicId->value.'/unplacedRecords', headers: $as)->assertStatus(200)->assertJsonPath('items.0.gone', true)->assertJsonPath('items.0.settled', true);
        $next = $this->importFrom($source);
        $this->assertSame(['memberships 0 0'], [$this->goneLine($next, 'memberships here that the source no longer gives')], 'A settled record is counted and listed no more.');
    }

    public function test_each_settlement_is_the_admins_and_each_refusal_writes_nothing(): void
    {
        $source = $this->source();
        [$adminId, $as] = $this->signedIn([Permission::SystemImportLinkCreate, Permission::SystemImportLinkDelete, Permission::SystemImportRunCreate, Permission::SystemImportRunSettleGoneRecord, Permission::SystemImportRunView]);
        $one = $this->memberships->plan();
        $family = $this->memberships->plan(3);
        $this->mapPlans($source, ['one' => $one, 'fam' => $family]);
        $bundle = static fn (string $id, ?string $group, bool $pays): ImportedRecord => self::personRecord($id, 'Sample '.$id, [ImportFields::HOUSEHOLD_REFERENCE => $group, ImportFields::HOUSEHOLD_PAYER => $pays]);
        $this->held->hold(
            $source->name(),
            $bundle('t1', null, false), $bundle('t2', null, false),
            $bundle('p1', 'hb', true), $bundle('p2', 'hb', false),
            $bundle('q1', 'hc', true), $bundle('q2', 'hc', false),
            $bundle('r1', 'hr', true),
            self::membershipRecord('t1:one', 't1', 'one', $this->day(-30), $this->day(30)),
            self::membershipRecord('t2:one', 't2', 'one', $this->day(-30), $this->day(30)),
            self::membershipRecord('p1:fam', 'p1', 'fam', $this->day(-30), $this->day(30)),
            self::membershipRecord('p2:fam', 'p2', 'fam', $this->day(-30), $this->day(30)),
        );
        $this->importFrom($source);
        $billedHere = $this->stored(Membership::class)->whereKey($this->link($source, 't2:one', ImportLinkType::Membership)->localId())->sole();
        $this->app->make(MembershipRepository::class)->changeBiller($billedHere, MembershipBiller::Here);
        $shared = $this->stored(Membership::class)->whereKey($this->link($source, 'p1:fam', ImportLinkType::Membership)->localId())->sole();
        $p2 = $this->stored(Person::class)->whereKey($this->link($source, 'p2')->localId())->sole();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $bundle('t1', null, false), $bundle('t2', null, false), $bundle('p1', 'hb', true), $bundle('q2', 'hc', false), $bundle('r1', null, false));
        $run = $this->importFrom($source);
        $settle = fn (string $type, string $reference, ?string $endsOn = null): TestResponse => $this->callOperation('POST', '/api/v1/importRuns/settleGoneRecord', ['pluginId' => $source->id->value, 'type' => $type, 'sourceReference' => $reference, ...($endsOn === null ? [] : ['endsOn' => $endsOn])], $as);
        $counts = $this->counts();

        $settle('memberships', 't2:one', $this->day(-1))->assertStatus(422)->assertJsonPath('error.code', 'inChargeElsewhere');
        $settle('people', 'p2', $this->day(-1))->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['endsOn']]]);
        $settle('people', 'q1')->assertStatus(409)->assertJsonPath('error.code', 'stillDependedOn');
        $queued = $this->runs()->start($source, true, null, null);
        $this->assertInstanceOf(ImportRunRecord::class, $queued);
        $waiting = $settle('memberships', 'p1:fam', $this->day(-1));
        $waiting->assertStatus(409)->assertJsonPath('error.code', 'runInProgress');
        $this->assertSame($counts, $this->counts(), 'No refusal writes anything.');
        $this->app->make(ImportEngine::class)->run($queued->publicId->value);
        $payerLines = array_filter($this->goneOf($run), static fn (array $line): bool => str_contains($line[2], 'pay for a household'));
        $this->assertContains(['people', 'q1'], array_map(static fn (array $line): array => [$line[0], $line[1]], array_values($payerLines)), 'The payer\'s gone line says they still pay for a household.');

        $last = (int) DB::table('audit_entries')->max('id');
        $first = $settle('memberships', 'p1:fam', $this->day(-1));
        $first->assertStatus(204);
        $corrections = DB::table('membership_period_corrections')->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $shared->id)->pluck('id'))->count();
        $settle('memberships', 'p2:fam', $this->day(-1))->assertStatus(204);
        $this->assertSame($corrections, DB::table('membership_period_corrections')->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $shared->id)->pluck('id'))->count(), 'The second record of the household\'s membership corrects nothing again.');
        $this->assertSame(1, $corrections);
        $settle('people', 'p2')->assertStatus(204);
        $settle('households', 'hr')->assertStatus(204);

        $entries = DB::table('audit_entries')->where('id', '>', $last)->whereIn('record_type', ['importLink', 'membershipPeriodCorrection', 'householdMember'])->get();
        $this->assertNotEmpty($entries);
        foreach ($entries as $entry) {
            $this->assertSame([$adminId->value, 'settleGoneImportRecord'], [$entry->actor_person_id, $entry->operation_id], 'Each entry of a settlement names the admin and the operation: '.$entry->record_type);
        }
        $this->assertSame(['householdMember', 'importLink', 'membershipPeriodCorrection'], array_values(array_unique($entries->pluck('record_type')->sort()->all())));
        foreach (['p1:fam' => ImportLinkType::Membership, 'p2:fam' => ImportLinkType::Membership, 'p2' => ImportLinkType::Person, 'hr' => ImportLinkType::Household] as $reference => $type) {
            $this->assertSame(ImportLinkEnd::Settled, $this->link($source, $reference, $type)->end_type, $reference);
        }
        $statuses = $this->app->make(MembershipStatusService::class);
        $this->assertSame(MembershipStatus::Grace, $statuses->getMembershipStatusAt($shared, $this->app->make(MembershipDays::class)->momentOf($this->day(0))), 'Ended yesterday, a membership the source bills reads grace for its plan\'s grace days, as the field says.');
        $this->assertNull($this->app->make(HouseholdRepository::class)->findForPerson($p2), 'The person settled is out of the household.');
        $this->assertNull($statuses->getStatusOnDate($p2, $this->day(1))->membership, 'And stands through its membership no more the next day.');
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

        $measures = array_column((array) $this->callOperation('GET', '/api/v1/importRuns/'.$refresh->publicId->value, headers: $as)->assertStatus(200)->json('comparison'), 'measure');
        $this->assertSame(['people', 'households', 'memberships'], $measures, 'Counts by type, and no line by plan or by standing.');
        $wholeMeasures = array_column((array) $this->callOperation('GET', '/api/v1/importRuns/'.$whole->publicId->value, headers: $as)->assertStatus(200)->json('comparison'), 'measure');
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
     * A run's comparison and its lines, for a failure's message.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    private function dump(ImportRunRecord $run): string
    {
        return (string) json_encode([$this->comparison($run), $this->differencesOf($run), $this->notPlacedOf($run)]);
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

    /**
     * How many rows the tables a settlement writes hold.
     *
     * @return array<string, int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach (['household_members', 'membership_period_corrections', 'audit_entries'] as $table) {
            $counts[$table] = $this->rows($table);
        }
        $counts['ended'] = $this->stored(ImportLink::class)->whereNotNull('ended_at')->count();

        return $counts;
    }

    /**
     * The lines of a run listing what the source no longer gives.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return list<array{0: string, 1: string, 2: string}> Type, reference and reason.
     */
    private function goneOf(ImportRunRecord $run): array
    {
        return array_values(DB::table('import_unplaced_records')->where('import_run_id', $run->id)->where('gone', true)->orderBy('id')->get()
            ->map(static fn (object $row): array => [(string) $row->type, (string) $row->source_reference, (string) $row->reason])->all());
    }

    /**
     * One line of a run's comparison, as its measure and its two figures.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  string  $measure  The end of the measure.
     */
    private function goneLine(ImportRunRecord $run, string $measure): string
    {
        foreach ($this->comparison($run) as [$name, $source, $here]) {
            if ($name === $measure) {
                return "memberships {$source} {$here}";
            }
        }

        return 'none';
    }
}
