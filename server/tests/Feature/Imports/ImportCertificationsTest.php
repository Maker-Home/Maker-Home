<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use App\Support\Requirements\RequirementToSet;
use App\Support\Settings\SettingChecks;
use Database\Fixtures\AreaFixture;
use Illuminate\Support\Facades\DB;
use Tests\Support\Certifications\CarriedPermissions;

/**
 * The groups a source's people are in bring the certifications the certification map says each stands
 * for (docs/design.md CERT-12, CERT-13, MIG-21, MIG-22): a person placed here who never held one is granted
 * it by the method `import`, from the group's day or the run's, and nothing is announced. A group the map
 * does not name brings nothing, a holding on record, revoked or not, is left as it is, a second run changes
 * nothing, a dry run grants nothing and counts the same, and the import revokes nothing from a person who
 * left a group, and brings one that requires an ID check without it (CERT-15). It grants none that carries
 * permissions, since no person stands behind it, and lists the person for an admin to grant it by hand
 * (PRM-7). Each group is a line of the comparison, in counts alone.
 */
final class ImportCertificationsTest extends ImportsTestCase
{
    use CarriedPermissions;

    public function test_a_person_in_a_mapped_group_is_granted_from_the_groups_day_and_a_second_run_changes_nothing(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $shop = $this->certification('Wood shop');
        $this->mapGroups($source, ['g-laser' => [$laser, $shop]]);
        $since = $this->day(-200);
        $this->held->hold(
            $source->name(),
            self::group('g-laser', 'Laser cutter sign-off'),
            self::group('g-door', 'Front door'),
            self::personRecord('a1', 'Aster Sample', [ImportFields::groupField(0) => 'g-laser', ImportFields::groupSinceField(0) => $since, ImportFields::groupField(1) => 'g-door']),
            self::personRecord('a2', 'Basil Sample', [ImportFields::groupField(0) => 'g-door']),
        );
        $outbox = $this->rows('hook_outbox');
        $jobs = $this->rows('jobs');

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $person = $this->person($source, 'a1');
        foreach ([$laser, $shop] as $certification) {
            $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->sole();
            $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();
            $this->assertSame([GrantMethod::Import, null, null, $since, null], [$grant->method, $grant->granted_by_person_id, $grant->note, $grant->period_starts_on, $holding->revoked_at]);
        }
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'a2')->id)->count(), 'A group the map does not name brings nothing.');
        $this->assertSame([$outbox, $jobs], [$this->rows('hook_outbox'), $this->rows('jobs')], 'Nothing is announced or queued for what an import brings.');
        $this->assertSame([], $this->unplacedOf($run));
        $this->assertSame(4, $run->madeCount, 'Two people and two grants are made.');
        $this->assertContains(['people in the group Laser cutter sign-off, against those of them holding its certifications here', 1, 1], $this->comparison($run));
        $this->assertContains(['people in the group Front door, which the certification map does not name', 2, 0], $this->comparison($run));
        $grants = $this->rows('certification_grants');
        $audited = DB::table('audit_entries')->count();

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 4], [$again->madeCount, $again->changedCount, $again->unchangedCount], 'The two people and the two holdings are each left unchanged.');
        $this->assertSame($grants, $this->rows('certification_grants'), 'A second run makes no second grant.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing is written again.');
        $this->assertContains(['people in the group Laser cutter sign-off, against those of them holding its certifications here', 1, 1], $this->comparison($again));
    }

    public function test_a_certification_is_brought_in_for_a_person_who_does_not_meet_its_requirements(): void
    {
        $source = $this->source(['readsGroups']);
        $orientation = $this->app->make(Certifications::class)->create(new CertificationFacts('Orientation '.$this->tail(), '', null, null, 30, 30, [], null, null, true, requirements: [new RequirementToSet(RequirementType::IdentityCheck), new RequirementToSet(RequirementType::Credential, null, CredentialAccepts::AccessCard)]));
        $this->mapGroups($source, ['g-orient' => [$orientation]]);
        $this->held->hold($source->name(), self::group('g-orient', 'Oriented'), self::personRecord('a1', 'Aster Sample', [ImportFields::groupField(0) => 'g-orient']));

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $person = $this->person($source, 'a1');
        $this->assertSame(0, DB::table('identity_checks')->where('person_id', $person->id)->count());
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $orientation->id)->sole();
        $this->assertSame(GrantMethod::Import, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole()->method, 'An import grants it without its requirements (CERT-12, MIG-24).');
    }

    public function test_a_certification_that_carries_permissions_is_never_granted_and_the_person_is_listed(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $steward = $this->carry($this->certification('Shop steward'), [Permission::AccessAreaView]);
        $this->mapGroups($source, ['g-shop' => [$laser, $steward]]);
        $this->held->hold($source->name(), self::group('g-shop', 'Shop crew'), self::personRecord('s1', 'Sorrel Sample', [ImportFields::groupField(0) => 'g-shop']));

        $run = $this->importFrom($source);

        $person = $this->person($source, 's1');
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $laser->id)->count(), 'One that carries nothing is granted as before.');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $steward->id)->count(), 'One that carries permissions is not.');
        $this->assertEquals([new UnplacedEntry('groups', 's1', "Not granted: {$steward->name} carries permissions. Grant it by hand.")], $this->notPlacedOf($run));
        $this->assertInstanceOf(Refusal::class, DB::transaction(fn (): bool|Refusal => $this->app->make(CertificationHoldings::class)->grantFromImport($this->people->person(), $steward, $this->day(0))), 'The grant itself refuses it.');
    }

    public function test_one_that_carries_permissions_whose_area_is_retired_is_not_granted_either(): void
    {
        $source = $this->source(['readsGroups']);
        $fixture = $this->app->make(AreaFixture::class);
        $areaFacts = $fixture->area();
        $area = $this->stored(Area::class)->where('public_id', $areaFacts->id)->sole();
        $steward = $this->carry($this->app->make(Certifications::class)->create(new CertificationFacts('Shop steward '.$this->tail(), '', $area, 365, Certification::RENEWAL_OPENS_DAYS, Certification::RENEWABLE_DAYS_AFTER_EXPIRY, [RenewalMethod::Grant], null, null, true)), [Permission::AccessAreaView], PermissionsWithin::Area);
        $fixture->retireStillNamed($areaFacts);
        $this->mapGroups($source, ['g-shop' => [$steward]]);
        $this->held->hold($source->name(), self::group('g-shop', 'Shop crew'), self::personRecord('s2', 'Tansy Sample', [ImportFields::groupField(0) => 'g-shop']));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('certification_id', $steward->id)->count());
        $this->assertEquals([new UnplacedEntry('groups', 's2', "Not granted: {$steward->name} carries permissions. Grant it by hand.")], $this->notPlacedOf($run));
    }

    public function test_a_group_the_source_gives_no_day_for_grants_from_the_runs_day(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', 'Laser cutter sign-off'), self::personRecord('b1', 'Clover Sample', [ImportFields::groupField(0) => 'g-laser']));

        $this->importFrom($source);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'b1')->id)->sole();
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();
        $this->assertSame($this->app->make(CertificationHoldings::class)->today(), $grant->period_starts_on);
    }

    public function test_two_groups_that_stand_for_one_certification_grant_it_once_from_the_earlier_day(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $this->mapGroups($source, ['g-old' => [$laser], 'g-new' => [$laser]]);
        $this->held->hold($source->name(), self::personRecord('c1', 'Cress Sample', [
            ImportFields::groupField(0) => 'g-new', ImportFields::groupSinceField(0) => $this->day(-10),
            ImportFields::groupField(1) => 'g-old', ImportFields::groupSinceField(1) => $this->day(-300),
        ]));

        $this->importFrom($source);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'c1')->id)->sole();
        $this->assertSame($this->day(-300), $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole()->period_starts_on);
    }

    public function test_a_holding_on_record_revoked_or_not_is_left_as_it_is(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $shop = $this->certification('Wood shop');
        $this->mapGroups($source, ['g-laser' => [$laser], 'g-shop' => [$shop]]);
        $this->held->hold($source->name(), self::personRecord('d1', 'Dill Sample'));
        $this->importFrom($source);
        $person = $this->person($source, 'd1');
        $holdings = $this->app->make(CertificationHoldings::class);
        $byHand = $holdings->grant($person, $laser, GrantMethod::Hand, ActedBy::system(), 'Checked one to one.');
        $this->assertInstanceOf(CertificationHolding::class, $byHand);
        $revoked = $holdings->grant($person, $shop, GrantMethod::Hand, ActedBy::system(), 'Checked one to one.');
        $this->assertInstanceOf(CertificationHolding::class, $revoked);
        $holdings->revoke($revoked, ActedBy::system(), 'Unsafe use.');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('d1', 'Dill Sample', [ImportFields::groupField(0) => 'g-laser', ImportFields::groupField(1) => 'g-shop']));
        $grants = $this->rows('certification_grants');

        $run = $this->importFrom($source);

        $this->assertSame($grants, $this->rows('certification_grants'), 'Neither a holding by hand nor a revoked one gains a grant.');
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $shop->id)->count(), 'What was revoked here is not given back.');
        $this->assertNotNull($revoked->fresh()?->revoked_at);
        $this->assertSame([0, 3], [$run->madeCount, $run->unchangedCount]);
    }

    public function test_a_dry_run_grants_nothing_and_counts_what_a_real_run_would(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', 'Laser cutter sign-off'), self::personRecord('e1', 'Elder Sample', [ImportFields::groupField(0) => 'g-laser']));
        $grants = $this->rows('certification_grants');
        $holdings = $this->rows('certification_holdings');

        $dry = $this->importFrom($source, dryRun: true);

        $this->assertSame([$grants, $holdings], [$this->rows('certification_grants'), $this->rows('certification_holdings')], 'A dry run places nothing.');
        $real = $this->importFrom($source);
        $this->assertSame([$real->madeCount, $real->unchangedCount], [$dry->madeCount, $dry->unchangedCount]);
        $this->assertSame($this->comparison($real), $this->comparison($dry));
        $this->assertContains(['people in the group Laser cutter sign-off, against those of them holding its certifications here', 1, 1], $this->comparison($dry));
    }

    public function test_a_person_who_left_the_group_is_listed_and_nothing_is_revoked(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', 'Laser cutter sign-off'), self::personRecord('f1', 'Fennel Sample', [ImportFields::groupField(0) => 'g-laser']));
        $this->importFrom($source);
        $person = $this->person($source, 'f1');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::group('g-laser', 'Laser cutter sign-off'), self::personRecord('f1', 'Fennel Sample'));

        $run = $this->importFrom($source);

        $this->assertNull($this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole()->revoked_at, 'The import revokes nothing.');
        $this->assertSame([['groups', 'f1', 'They hold a certification the import brought from a group they are no longer in at the source. The import revokes nothing, so it waits for an admin to decide.', $person->id]], $this->differencesOf($run));
        $this->assertContains(['people in the group Laser cutter sign-off, against those of them holding its certifications here', 0, 0], $this->comparison($run));
    }

    public function test_a_day_that_is_not_a_day_grants_nothing_from_that_group(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', 'Laser cutter sign-off'), self::personRecord('h1', 'Hazel Sample', [ImportFields::groupField(0) => 'g-laser', ImportFields::groupSinceField(0) => 'last spring']));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'h1')->id)->count());
        $this->assertEquals([new UnplacedEntry('groups', 'h1', 'Its first day in the group Laser cutter sign-off is not a day, so the certifications that group stands for are not granted from it.')], $this->notPlacedOf($run));
    }

    public function test_a_deleted_certification_the_map_names_is_not_granted(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $this->app->make(Certifications::class)->delete($laser);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', 'Laser cutter sign-off'), self::personRecord('i1', 'Iris Sample', [ImportFields::groupField(0) => 'g-laser']));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'i1')->id)->count());
        $this->assertContains(['people in the group Laser cutter sign-off, which the certification map does not name', 1, 0], $this->comparison($run));
    }

    public function test_a_refresh_of_one_person_grants_and_gives_no_line_by_group(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification('Laser cutter');
        $this->held->hold($source->name(), self::group('g-laser', 'Laser cutter sign-off'), self::personRecord('j1', 'Juniper Sample', [ImportFields::groupField(0) => 'g-laser']));
        $this->importFrom($source);
        $person = $this->person($source, 'j1');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'Nothing is granted before the map names the group.');
        $this->mapGroups($source, ['g-laser' => [$laser]]);

        $run = $this->importFrom($source, person: $person);

        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->assertSame([], array_values(array_filter($this->comparison($run), static fn (array $line): bool => str_starts_with($line[0], 'people in the group'))), 'A refresh says nothing of one person\'s groups.');
    }

    public function test_the_map_refuses_an_entry_that_names_no_certification(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $laser = $this->certification('Laser cutter');

        $this->assertNull($checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => [$laser->public_id]]]));
        $this->assertNull($checks->problem(ImportSettings::CERTIFICATION_MAP, []));
        $this->assertSame('The certification map is an object of import sources by name.', $checks->problem(ImportSettings::CERTIFICATION_MAP, ['a list']));
        $this->assertSame("The certification map's entry for Source is an object of the source's group ids.", $checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => [$laser->public_id]]));
        $this->assertSame("The certification map's entry for Source's group g1 is a list of one or more certifications.", $checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => []]]));
        $this->assertSame("The certification map's entry for Source's group g1 is a list of one or more certifications.", $checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => $laser->public_id]]));
        $this->assertSame("The certification map's entry for Source's group g2 names no certification here.", $checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => [$laser->public_id], 'g2' => [$laser->public_id, 'AAAAAAAAAAAAAAAAAAAAAA']]]));
    }

    /**
     * A certification of the test's own, granted by hand and renewed by a new grant, valid for a year.
     *
     * @param  string  $name  What it is called, before the test's own tail.
     */
    private function certification(string $name): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationFacts($name.' '.$this->tail(), '', null, 365, Certification::RENEWAL_OPENS_DAYS, Certification::RENEWABLE_DAYS_AFTER_EXPIRY, [RenewalMethod::Grant], null, null, true));
    }

    /**
     * Map a source's groups to certifications here.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  array<string, list<Certification>>  $groups  The certifications each group stands for, by the source's id for it.
     */
    private function mapGroups(InstalledPlugin $source, array $groups): void
    {
        $map = $this->settings->structured(ImportSettings::CERTIFICATION_MAP);
        $map[$source->name()] = array_map(static fn (array $certifications): array => array_map(static fn (Certification $certification): string => $certification->public_id, $certifications), $groups);
        $this->settings->set(ImportSettings::CERTIFICATION_MAP, $map);
    }

    /**
     * A group as a source holds it.
     *
     * @param  string  $outsideId  The source's id.
     * @param  string  $name  Its name.
     */
    private static function group(string $outsideId, string $name): ImportedRecord
    {
        return new ImportedRecord(ImportType::Groups, $outsideId, [ImportFields::NAME => $name]);
    }

    /**
     * A person a source's record was placed on.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $outsideId  The source's id for them.
     */
    private function person(InstalledPlugin $source, string $outsideId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $outsideId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
