<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Memberships\MembershipImportFreshness;
use App\Contracts\People\ContactDetailsCharge;
use App\Models\Imports\ImportLink;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\Integrations\InstalledProvider;
use Carbon\CarbonImmutable;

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
        $charge = $this->app->make(ContactDetailsCharge::class);
        $start = CarbonImmutable::now()->startOfSecond();

        $this->travelTo($start);
        $this->importFrom($source);
        $fresh = $this->linked($source, 'f1');
        $other = $this->linked($source, 'f2');
        $this->assertEquals($start->toDateTimeImmutable(), $charge->lastBroughtAt($fresh));

        $this->travelTo($start->addHour());
        $this->importFrom($source, dryRun: true);
        $this->importFrom($source, person: $other);
        $this->assertEquals($start->toDateTimeImmutable(), $charge->lastBroughtAt($fresh), 'A dry run and another person\'s refresh bring nothing of theirs.');
        $this->assertEquals($start->addHour()->toDateTimeImmutable(), $charge->lastBroughtAt($other));

        $this->travelTo($start->addHours(2));
        $this->importFrom($source, person: $fresh);
        $this->assertEquals($start->addHours(2)->toDateTimeImmutable(), $charge->lastBroughtAt($fresh));
        $this->assertNull($charge->lastBroughtAt($this->people->person()), 'A person no source brings was never brought.');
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
        $link = $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', 'm1:one')->sole();
        $membership = $this->stored(Membership::class)->whereKey($link->localId())->sole();
        $this->travelTo($start->addHour());
        $this->importFrom($source, dryRun: true);

        $this->assertEquals([$membership->id => $start->toDateTimeImmutable(), $own->id => null], $freshness->lastBroughtAt([$membership, $own]), 'A dry run brings nothing, and a membership billed here was never brought.');
    }

    /**
     * The person a source's record was placed as.
     *
     * @param  InstalledProvider  $source  The source.
     * @param  string  $outsideId  The record's id at the source.
     */
    private function linked(InstalledProvider $source, string $outsideId): Person
    {
        $link = $this->stored(ImportLink::class)->where('provider_id', $source->recordId)->where('source_reference', $outsideId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
