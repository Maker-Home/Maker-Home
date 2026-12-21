<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Models\Areas\Area;
use App\Models\Areas\AreaCertification;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Certifications\Certifications;
use App\Support\Certifications\CertificationDetails;
use App\Support\Imports\ImportFields;
use App\Support\Integrations\InstalledPlugin;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;

/**
 * The orientation of a member an import brings is recorded as completed (docs/design.md MIG-24, MEM-22): a
 * person placed who is a member in good standing or in grace is granted each certification entering
 * requires, as an import grants one, its period starting on the first day the source says they became a
 * member; a person with no membership is granted nothing, a second run nothing again, and a dry run writes
 * nothing.
 * The test's database holds what other tests left, so each test looks only at the people it made.
 */
final class ImportedOrientationTest extends ImportsTestCase
{
    public function test_a_member_placed_is_granted_what_entering_requires_from_the_day_they_joined_once_and_a_dry_run_grants_nothing(): void
    {
        $orientation = $this->requiredToEnter();
        $source = $this->source();
        $this->mapPlans($source, ['level' => $this->memberships->plan()]);
        $joined = $this->day(-400);
        $this->held->hold(
            $source->name(),
            self::personRecord('o1', 'Orris Sample'),
            self::personRecord('o2', 'Oxlip Sample'),
            new ImportedRecord(ImportType::Memberships, 'o1:level', [
                ImportFields::PERSON_REFERENCE => 'o1',
                ImportFields::PLAN_REFERENCE => 'level',
                ImportFields::PAID_THROUGH => $this->day(20),
                ImportFields::IN_FORCE => true,
                ImportFields::MEMBER_SINCE => $joined,
            ]),
        );

        $this->importFrom($source, dryRun: true);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('certification_id', $orientation->id)->count(), 'A dry run grants nothing.');

        $this->importFrom($source);

        $member = $this->person($source, 'o1');
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $member->id)->where('certification_id', $orientation->id)->sole();
        $grant = DB::table('certification_grants')->where('certification_holding_id', $holding->id)->sole();
        $this->assertSame([GrantMethod::Import->value, null, $joined], [$grant->method, $grant->granted_by_person_id, $grant->period_starts_on]);
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'o2')->id)->where('certification_id', $orientation->id)->count(), 'A person with no membership comes to the orientation.');

        $this->importFrom($source);

        $this->assertSame(1, DB::table('certification_grants')->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)->where('certification_id', $orientation->id)->select('id'))->count(), 'A second run grants nothing again.');
    }

    /**
     * A certification of the test's own, never expiring, that an area at the top of the test's own marks as
     * required to enter.
     */
    private function requiredToEnter(): Certification
    {
        $certification = $this->app->make(Certifications::class)->create(new CertificationDetails('Orientation '.$this->tail(), '', null, null, Certification::RENEWAL_OPENS_DAYS, Certification::RENEWABLE_DAYS_AFTER_EXPIRY, [RenewalMethod::Grant], null, null));
        $area = $this->stored(Area::class)->where('public_id', $this->app->make(AreaFixture::class)->area('Orientation building')->id)->sole();
        DB::transaction(static function () use ($area, $certification): void {
            (new AreaCertification(['area_id' => $area->id, 'certification_id' => $certification->id, 'required' => true]))->save();
        });

        return $certification;
    }

    /**
     * The person a record of the source is linked to.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the record.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
