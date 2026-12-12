<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\People\ContactDetailsOwnership;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Imports\HandLinks;
use App\Support\Imports\ImportFields;
use App\Support\Imports\UndoneLinks;
use App\Support\Integrations\InstalledPlugin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * When the import source last brought a person (docs/design.md MIG-29), as the person's answer carries
 * it: the end of the last run that wrote and read them, a whole run or one for them alone, and never a
 * dry run's or another person's refresh.
 */
final class ImportedDetailsChargeTest extends ImportsTestCase
{
    public function test_the_last_run_that_read_a_person_is_when_they_were_last_brought(): void
    {
        $source = $this->source();
        $this->held->hold($source->name(), self::personRecord('f1', 'Fresh Sample'), self::personRecord('f2', 'Other Sample'));
        $charge = $this->app->make(ContactDetailsOwnership::class);
        $start = CarbonImmutable::now()->startOfSecond();

        $this->travelTo($start);
        $this->importFrom($source);
        $fresh = $this->linked($source, 'f1');
        $other = $this->linked($source, 'f2');
        $this->assertEquals($start->toDateTimeImmutable(), $charge->getLastImportedAt($fresh));

        $this->travelTo($start->addHour());
        $this->importFrom($source, dryRun: true);
        $this->importFrom($source, person: $other);
        $this->assertEquals($start->toDateTimeImmutable(), $charge->getLastImportedAt($fresh), 'A dry run and another person\'s refresh bring nothing of theirs.');
        $this->assertEquals($start->addHour()->toDateTimeImmutable(), $charge->getLastImportedAt($other));

        $this->travelTo($start->addHours(2));
        $this->importFrom($source, person: $fresh);
        $this->assertEquals($start->addHours(2)->toDateTimeImmutable(), $charge->getLastImportedAt($fresh));
        $this->assertNull($charge->getLastImportedAt($this->people->person()), 'A person no source brings was never brought.');
    }

    public function test_the_last_run_that_brought_a_membership_is_when_it_was_last_brought_and_one_billed_here_never_was(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('m1', 'Kept Sample'), self::membershipRecord('m1:one', 'm1', 'one', $this->day(-10), $this->day(20)));
        $freshness = $this->app->make(MembershipImportFreshness::class);
        $start = CarbonImmutable::now()->startOfSecond();
        $own = $this->memberships->inGoodStanding($plan);

        $this->travelTo($start);
        $this->importFrom($source);
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'm1:one')->sole();
        $membership = $this->stored(Membership::class)->whereKey($link->localId())->sole();
        $this->travelTo($start->addHour());
        $this->importFrom($source, dryRun: true);

        $this->assertEquals([$membership->id => $start->toDateTimeImmutable(), $own->id => null], $freshness->getLastImportedAt([$membership, $own]), 'A dry run brings nothing, and a membership billed here was never brought.');
    }

    public function test_a_record_the_newest_whole_run_lists_as_gone_reads_as_not_brought_by_it(): void
    {
        $source = $this->source();
        $plan = $this->memberships->plan();
        $this->mapPlans($source, ['one' => $plan]);
        $this->held->hold($source->name(), self::personRecord('g1', 'Gone Sample'), self::personRecord('g2', 'Kept Sample'), self::membershipRecord('g1:one', 'g1', 'one', $this->day(-10), $this->day(20)));
        $charge = $this->app->make(ContactDetailsOwnership::class);
        $freshness = $this->app->make(MembershipImportFreshness::class);
        $start = CarbonImmutable::now()->startOfSecond();
        $this->travelTo($start);
        $this->importFrom($source);
        $gone = $this->linked($source, 'g1');
        $membership = $this->stored(Membership::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'g1:one')->sole()->localId())->sole();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('g2', 'Kept Sample'));

        $this->travelTo($start->addHour());
        $this->importFrom($source);

        $this->assertNull($charge->getLastImportedAt($gone), 'The run that listed the person as gone did not bring them.');
        $this->assertNull($freshness->getLastImportedAt([$membership])[$membership->id], 'Nor their membership.');
        $this->assertEquals($start->addHour()->toDateTimeImmutable(), $charge->getLastImportedAt($this->linked($source, 'g2')));
    }

    public function test_a_refresh_of_anyone_in_the_household_brings_its_membership(): void
    {
        $source = $this->source();
        $family = $this->memberships->plan(3);
        $this->mapPlans($source, ['fam' => $family]);
        $member = static fn (string $id, bool $pays): ImportedRecord => self::personRecord($id, 'Sample '.$id, [ImportFields::HOUSEHOLD_REFERENCE => 'hf', ImportFields::HOUSEHOLD_PAYER => $pays]);
        $this->held->hold($source->name(), $member('f1', true), $member('f2', false), self::membershipRecord('f1:fam', 'f1', 'fam', $this->day(-10), $this->day(20)), self::membershipRecord('f2:fam', 'f2', 'fam', $this->day(-10), $this->day(20)));
        $freshness = $this->app->make(MembershipImportFreshness::class);
        $start = CarbonImmutable::now()->startOfSecond();
        $this->travelTo($start);
        $this->importFrom($source);
        $membership = $this->stored(Membership::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'f1:fam')->sole()->localId())->sole();

        $this->travelTo($start->addHour());
        $this->importFrom($source, person: $this->linked($source, 'f2'));

        $this->assertEquals([$membership->id => $start->addHour()->toDateTimeImmutable()], $freshness->getLastImportedAt([$membership]), 'A member who does not pay brings the household\'s membership by their refresh.');
    }

    public function test_a_households_membership_whose_payers_link_was_undone_reads_as_not_brought_by_later_runs(): void
    {
        $source = $this->source();
        $this->mapPlans($source, ['fam' => $this->memberships->plan(3)]);
        $member = static fn (string $id, bool $pays): ImportedRecord => self::personRecord($id, 'Sample '.$id, [ImportFields::HOUSEHOLD_REFERENCE => 'hu', ImportFields::HOUSEHOLD_PAYER => $pays]);
        $this->held->hold($source->name(), $member('u1', true), $member('u2', false), self::membershipRecord('u1:fam', 'u1', 'fam', $this->day(-10), $this->day(20)), self::membershipRecord('u2:fam', 'u2', 'fam', $this->day(-10), $this->day(20)));
        $freshness = $this->app->make(MembershipImportFreshness::class);
        $start = CarbonImmutable::now()->startOfSecond();
        $this->travelTo($start);
        $this->importFrom($source);
        $membership = $this->stored(Membership::class)->whereKey($this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', 'u1:fam')->sole()->localId())->sole();
        $payer = $this->linked($source, 'u1');
        $links = $this->app->make(HandLinks::class);
        $this->assertInstanceOf(UndoneLinks::class, $this->actors->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $links->unlinkPerson($source, $payer))));

        $this->travelTo($start->addHour());
        $this->importFrom($source);

        $this->assertNull($freshness->getLastImportedAt([$membership])[$membership->id], 'The one record that writes it, its payer\'s, leads to it no more, so no run brings it.');
    }

    /**
     * The person a source's record was placed as.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The record's id at the source.
     */
    private function linked(InstalledPlugin $source, string $externalId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('source_reference', $externalId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
