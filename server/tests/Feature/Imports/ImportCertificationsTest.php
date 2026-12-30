<?php

declare(strict_types=1);

namespace Tests\Feature\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationState;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Requirements\CredentialAccepts;
use App\Enums\Requirements\RequirementType;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationGrant;
use App\Models\Certifications\CertificationHolding;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CertificationPermissions;
use App\Services\Certifications\Certifications;
use App\Services\Imports\ImportComparison;
use App\Services\Imports\ImportedCertifications;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Requirements\RequirementToSet;
use App\Support\Settings\SettingChecks;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\Samples\CertificationSamples;
use Illuminate\Support\Facades\DB;
use Tests\Support\Certifications\CarriedPermissions;

/**
 * The groups a source's people are in bring the certifications the certification map says each stands for, granted
 * by the method `import`, a group the map does not name getting a certification made (CERT-12, CERT-13, MIG-21,
 * MIG-22, CERT-15, PRM-7).
 */
final class ImportCertificationsTest extends ImportsTestCase
{
    use CarriedPermissions;

    public function test_a_person_in_a_mapped_group_is_granted_from_the_groups_day_and_a_second_run_changes_nothing(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $shop = $this->certification('Wood shop');
        $this->mapGroups($source, ['g-laser' => [$laser, $shop], 'g-door' => []]);
        $since = $this->day(-200);
        $this->held->hold(
            $source->name(),
            self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'),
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
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'a2')->id)->count(), 'A group the map marks with an empty entry brings nothing.');
        $this->assertSame([$outbox, $jobs], [$this->rows('hook_outbox'), $this->rows('jobs')], 'Nothing is announced or queued for what an import brings.');
        $this->assertSame([], $this->unplacedOf($run));
        $this->assertSame(4, $run->madeCount, 'Two people and two grants are made.');
        $this->assertContains(['people in the group '.CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off, against those of them holding its certifications here', 1, 1], $this->comparison($run));
        $this->assertContains(['people in the group Front door, which is not a certification', 2, 0], $this->comparison($run));
        $grants = $this->rows('certification_grants');
        $audited = DB::table('audit_entries')->count();

        $again = $this->importFrom($source);

        $this->assertSame([0, 0, 4], [$again->madeCount, $again->changedCount, $again->unchangedCount], 'The two people and the two holdings are each left unchanged.');
        $this->assertSame($grants, $this->rows('certification_grants'), 'A second run makes no second grant.');
        $this->assertSame($audited, DB::table('audit_entries')->count(), 'Nothing is written again.');
        $this->assertContains(['people in the group '.CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off, against those of them holding its certifications here', 1, 1], $this->comparison($again));
    }

    public function test_a_certification_is_brought_in_for_a_person_who_does_not_meet_its_requirements(): void
    {
        $source = $this->source(['readsGroups']);
        $orientation = $this->app->make(Certifications::class)->create(new CertificationDetails('Orientation '.$this->tail(), '', null, null, 30, 30, [], null, null, requirements: [new RequirementToSet(RequirementType::IdentityCheck), new RequirementToSet(RequirementType::Credential, null, CredentialAccepts::AccessCard)]));
        $this->mapGroups($source, ['g-orient' => [$orientation]]);
        $this->held->hold($source->name(), self::group('g-orient', 'Oriented'), self::personRecord('a1', 'Aster Sample', [ImportFields::groupField(0) => 'g-orient']));

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $person = $this->person($source, 'a1');
        $this->assertSame(0, DB::table('identity_checks')->where('person_id', $person->id)->count());
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $orientation->id)->sole();
        $this->assertSame(GrantMethod::Import, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole()->method, 'An import grants it without its requirements (CERT-12, MIG-24).');
    }

    public function test_a_group_tied_to_a_certification_that_carries_permissions_grants_it_to_its_people_as_the_imports_grant(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $steward = $this->carry($this->certification('Shop steward'), [Permission::AccessAreaView]);
        $this->mapGroups($source, ['g-shop' => [$laser, $steward]]);
        $this->held->hold($source->name(), self::group('g-shop', 'Shop crew'), self::personRecord('s1', 'Sorrel Sample', [ImportFields::groupField(0) => 'g-shop']));

        $run = $this->importFrom($source);

        $person = $this->person($source, 's1');
        foreach ([$laser, $steward] as $certification) {
            $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->sole();
            $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();
            $this->assertSame([GrantMethod::Import, null, null], [$grant->method, $grant->granted_by_person_id, $holding->revoked_at], "{$certification->name} is granted as the import grants one.");
        }
        $this->assertSame([], $this->unplacedOf($run));
    }

    public function test_a_group_the_source_gives_no_day_for_grants_from_the_runs_day(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), self::personRecord('b1', 'Clover Sample', [ImportFields::groupField(0) => 'g-laser']));

        $this->importFrom($source);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'b1')->id)->sole();
        $grant = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole();
        $this->assertSame($this->app->make(CertificationHoldings::class)->today(), $grant->period_starts_on);
    }

    public function test_two_groups_that_stand_for_one_certification_grant_it_once_from_the_earlier_day(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-old' => [$laser], 'g-new' => [$laser]]);
        $this->held->hold($source->name(), self::personRecord('c1', 'Cress Sample', [
            ImportFields::groupField(0) => 'g-new', ImportFields::groupSinceField(0) => $this->day(-10),
            ImportFields::groupField(1) => 'g-old', ImportFields::groupSinceField(1) => $this->day(-300),
        ]));

        $this->importFrom($source);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'c1')->id)->sole();
        $this->assertSame($this->day(-300), $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole()->period_starts_on);
    }

    public function test_a_holding_that_counts_is_left_as_it_is_and_a_second_run_changes_nothing(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::personRecord('d1', 'Dill Sample'));
        $this->importFrom($source);
        $person = $this->person($source, 'd1');
        $byHand = $this->app->make(CertificationHoldings::class)->grant($person, $laser, GrantMethod::Hand, ActedBy::system(), 'Checked one to one.');
        $this->assertInstanceOf(CertificationHolding::class, $byHand);
        $held = $byHand->fresh()?->getAttributes();
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::personRecord('d1', 'Dill Sample', [ImportFields::groupField(0) => 'g-laser']));
        $grants = $this->rows('certification_grants');

        $run = $this->importFrom($source);
        $again = $this->importFrom($source);

        $this->assertSame($grants, $this->rows('certification_grants'), 'A holding that counts gains no grant.');
        $this->assertSame($held, $byHand->fresh()?->getAttributes(), 'It stands as it was.');
        $this->assertSame([[0, 2], [0, 2]], [[$run->madeCount, $run->unchangedCount], [$again->madeCount, $again->unchangedCount]], 'The person and the holding are left unchanged by each run.');
    }

    public function test_a_dry_run_grants_nothing_and_counts_what_a_real_run_would(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), self::personRecord('e1', 'Elder Sample', [ImportFields::groupField(0) => 'g-laser']));
        $grants = $this->rows('certification_grants');
        $holdings = $this->rows('certification_holdings');

        $dry = $this->importFrom($source, dryRun: true);

        $this->assertSame([$grants, $holdings], [$this->rows('certification_grants'), $this->rows('certification_holdings')], 'A dry run places nothing.');
        $real = $this->importFrom($source);
        $this->assertSame([$real->madeCount, $real->unchangedCount], [$dry->madeCount, $dry->unchangedCount]);
        $this->assertSame($this->comparison($real), $this->comparison($dry));
        $this->assertContains(['people in the group '.CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off, against those of them holding its certifications here', 1, 1], $this->comparison($dry));
    }

    public function test_a_person_who_left_the_group_has_the_certification_it_brought_revoked_by_the_run_and_is_listed(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), self::personRecord('f1', 'Fennel Sample', [ImportFields::groupField(0) => 'g-laser']));
        $this->importFrom($source);
        $person = $this->person($source, 'f1');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), self::personRecord('f1', 'Fennel Sample'));

        $run = $this->importFrom($source);

        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole();
        $this->assertNotNull($holding->revoked_at);
        $this->assertSame([null, null, ImportedCertifications::LEFT_GROUP_REASON], [$holding->revoked_by_person_id, $holding->revoked_by_integration_key_id, $holding->revocation_reason], 'The system revokes it, naming nobody.');
        $this->assertSame([['groups', 'f1', sprintf(ImportedCertifications::REVOKED_FROM, CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), $person->id]], $this->differencesOf($run));
        $this->assertContains(['people in the group '.CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off, against those of them holding its certifications here', 0, 0], $this->comparison($run));
    }

    public function test_a_person_a_group_gives_again_is_granted_again_what_the_import_revoked(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $group = self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off');
        $this->held->hold($source->name(), $group, self::personRecord('f2', 'Fescue Sample', [ImportFields::groupField(0) => 'g-laser']));
        $this->importFrom($source);
        $person = $this->person($source, 'f2');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $group, self::personRecord('f2', 'Fescue Sample'));
        $this->importFrom($source);
        $this->held->clear($source->name());
        $this->held->hold($source->name(), $group, self::personRecord('f2', 'Fescue Sample', [ImportFields::groupField(0) => 'g-laser']));

        $run = $this->importFrom($source);

        $holdings = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->orderBy('id')->get();
        $this->assertCount(2, $holdings, 'A new holding beside the one revoked.');
        $this->assertSame([true, false], [$holdings[0]->revoked_at !== null, $holdings[1]->revoked_at !== null]);
        $this->assertSame(GrantMethod::Import, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holdings[1]->id)->sole()->method);
        $this->assertSame([], $this->differencesOf($run));
    }

    public function test_a_holding_revoked_here_by_hand_is_granted_again_as_a_new_holding_while_the_group_gives_the_person(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $record = self::personRecord('f3', 'Foxtail Sample', [ImportFields::groupField(0) => 'g-laser']);
        $group = self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off');
        $this->held->hold($source->name(), $group, $record);
        $this->importFrom($source);
        $person = $this->person($source, 'f3');
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->sole();
        $this->app->make(CertificationHoldings::class)->revoke($holding, ActedBy::person($this->people->person()), 'Unsafe use.');

        $run = $this->importFrom($source);

        $holdings = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->orderBy('id')->get();
        $this->assertCount(2, $holdings, 'A new holding beside the one revoked by hand.');
        $this->assertSame([true, false], [$holdings[0]->revoked_at !== null, $holdings[1]->revoked_at !== null]);
        $this->assertSame(GrantMethod::Import, $this->stored(CertificationGrant::class)->where('certification_holding_id', $holdings[1]->id)->sole()->method);
        $this->assertSame([], $this->differencesOf($run));
    }

    public function test_a_holding_that_expired_is_given_a_new_grant_on_the_same_holding_by_the_next_run_that_finds_the_person_in_the_group(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $group = self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off');
        $this->held->hold($source->name(), $group, self::personRecord('f5', 'Feverfew Sample', [ImportFields::groupField(0) => 'g-laser', ImportFields::groupSinceField(0) => $this->day(-400)]));
        $this->importFrom($source);
        $person = $this->person($source, 'f5');
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $laser->id)->sole();
        $holdings = $this->app->make(CertificationHoldings::class);
        $this->assertSame(CertificationState::Expired, $this->stateOf($holdings, $holding, $laser), 'A period of 365 days from 400 days ago has ended.');

        $this->importFrom($source);

        $this->assertSame([$holding->id], $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $laser->id)->pluck('id')->all(), 'The same holding.');
        $grants = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->orderBy('id')->get();
        $this->assertCount(2, $grants);
        $this->assertSame([GrantMethod::Import, $this->day(-35)], [$grants[1]->method, $grants[1]->period_starts_on], 'Renewed from the day after its period ended, as a renewal starts.');
        $this->assertSame(CertificationState::Current, $this->stateOf($holdings, $holding->refresh(), $laser), 'They hold it again.');
    }

    public function test_a_holding_granted_by_hand_is_left_when_its_person_is_in_no_group_for_it(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $group = self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off');
        $this->held->hold($source->name(), $group, self::personRecord('f4', 'Fireweed Sample'));
        $this->importFrom($source);
        $person = $this->person($source, 'f4');
        $byHand = $this->app->make(CertificationHoldings::class)->grant($person, $laser, GrantMethod::Hand, ActedBy::system(), 'Checked one to one.');
        $this->assertInstanceOf(CertificationHolding::class, $byHand);

        $run = $this->importFrom($source);

        $this->assertNull($byHand->fresh()?->revoked_at, 'It is this system\'s record.');
        $this->assertSame([], $this->differencesOf($run));
    }

    public function test_a_day_that_is_not_a_day_grants_nothing_from_that_group(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), self::personRecord('h1', 'Hazel Sample', [ImportFields::groupField(0) => 'g-laser', ImportFields::groupSinceField(0) => 'last spring']));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'h1')->id)->count());
        $this->assertEquals([new UnplacedEntry('groups', 'h1', 'Their first day in the group '.CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off at the source is not a day, so the certifications that group stands for are not granted to them from it.')], $this->notPlacedOf($run));
    }

    public function test_a_deleted_certification_the_map_names_is_not_granted(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->app->make(Certifications::class)->delete($laser);
        $this->mapGroups($source, ['g-laser' => [$laser]]);
        $this->held->hold($source->name(), self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), self::personRecord('i1', 'Iris Sample', [ImportFields::groupField(0) => 'g-laser']));

        $run = $this->importFrom($source);

        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'i1')->id)->count());
        $this->assertContains(['people in the group '.CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off, whose certifications here are deleted', 1, 0], $this->comparison($run));
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Certification->value)->count(), 'A hand entry that names a deleted certification makes none.');
    }

    public function test_a_refresh_of_one_person_grants_and_gives_no_line_by_group(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-laser' => []]);
        $this->held->hold($source->name(), self::group('g-laser', CertificationSamples::CERTIFICATIONS['laserCutter'][0].' sign-off'), self::personRecord('j1', 'Juniper Sample', [ImportFields::groupField(0) => 'g-laser']));
        $this->importFrom($source);
        $person = $this->person($source, 'j1');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count(), 'Nothing is granted while the map marks the group as no certification.');
        $this->mapGroups($source, ['g-laser' => [$laser]]);

        $run = $this->importFrom($source, person: $person);

        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->count());
        $this->assertSame([], array_values(array_filter($this->comparison($run), static fn (array $line): bool => str_starts_with($line[0], 'people in the group'))), 'A refresh says nothing of one person\'s groups.');
    }

    public function test_a_group_the_map_does_not_name_gets_a_certification_made_and_linked(): void
    {
        $source = $this->source(['readsGroups']);
        $this->held->hold($source->name(), self::group('g-saw', CertificationSamples::CERTIFICATIONS['tableSaw'][0].' sign-off '.$this->tail(), 'Safe use of the table saw.'));

        $run = $this->importFrom($source);

        $this->assertNull($run->failure);
        $made = $this->madeFor($source, 'g-saw');
        $this->assertStringStartsWith(CertificationSamples::CERTIFICATIONS['tableSaw'][0].' sign-off ', $made->name);
        $this->assertSame(['Safe use of the table saw.', null, null, null, null, false, false, false], [$made->description, $made->validity_days, $made->program_id, $made->area_id, $made->retired_at, $made->renews_by_grant, $made->renews_by_program, $made->renews_by_refresher_program]);
        $this->assertFalse($this->app->make(CertificationPermissions::class)->carries($made), 'It carries no permissions.');
        $this->assertSame(0, DB::table('requirements')->where('certification_id', $made->id)->count(), 'It requires nothing.');
        $this->assertSame(1, $run->madeCount);
        $this->assertContains(['groups', 'g-saw', "This group was brought as a new certification here, {$made->name}, of no area.", null], $this->differencesOf($run));
        $this->assertSame(['Look at whether the group is a certification at all; if not, delete it and mark the group with an empty entry in the certification map', 'here'], $this->stepOf($run, 'groups', 'g-saw'));
        $line = $this->entryOf($run, 'groups', 'g-saw');
        $this->assertSame([$made->name, PluginReferenceType::Certification, $made->public_id], [$line->name, $line->recordType, $line->record?->id->value], 'Its line names the group and the certification made.');
    }

    public function test_a_made_certification_is_managed_from_the_area_its_groups_name_holds(): void
    {
        $source = $this->source(['readsGroups']);
        $fixture = $this->app->make(AreaFixture::class);
        $shop = $fixture->area('Wood Shop');
        $lasers = $fixture->area('Laser Room');
        $this->held->hold(
            $source->name(),
            self::group('g-before', strtoupper($shop->name).'  -  '.CertificationSamples::CERTIFICATIONS['tableSaw'][0]),
            self::group('g-after', 'Orientation - '.$lasers->name),
            self::group('g-none', 'Nowhere '.$this->tail().' - Bandsaw'),
        );

        $this->importFrom($source);

        $areaOf = fn (string $group): ?string => $this->stored(Area::class)->whereKey($this->madeFor($source, $group)->area_id)->first()?->public_id;
        $this->assertSame([$shop->id, $lasers->id, null], [$areaOf('g-before'), $areaOf('g-after'), $areaOf('g-none')]);
    }

    public function test_a_made_certification_is_granted_to_its_groups_people_in_the_same_run(): void
    {
        $source = $this->source(['readsGroups']);
        $since = $this->day(-90);
        $this->held->hold(
            $source->name(),
            self::group('g-lathe', 'Lathe '.$this->tail()),
            self::personRecord('k1', 'Kale Sample', [ImportFields::groupField(0) => 'g-lathe', ImportFields::groupSinceField(0) => $since]),
            self::personRecord('k2', 'Kelp Sample', [ImportFields::groupField(0) => 'g-lathe']),
        );

        $run = $this->importFrom($source);

        $made = $this->madeFor($source, 'g-lathe');
        $days = [];
        foreach (['k1', 'k2'] as $externalId) {
            $holding = $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, $externalId)->id)->where('certification_id', $made->id)->sole();
            $days[] = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->sole()->period_starts_on;
        }
        $this->assertSame([$since, $this->app->make(CertificationHoldings::class)->today()], $days);
        $this->assertSame(5, $run->madeCount, 'Two people, one certification and two grants.');
        $this->assertContains(["people in the group {$made->name}, against those of them holding its certifications here", 2, 2], $this->comparison($run));
    }

    public function test_a_second_run_makes_nothing_more_and_grants_from_the_link(): void
    {
        $source = $this->source(['readsGroups']);
        $this->held->hold($source->name(), self::group('g-mill', 'Mill '.$this->tail()), self::personRecord('l1', 'Lovage Sample', [ImportFields::groupField(0) => 'g-mill']));
        $this->importFrom($source);
        $made = $this->madeFor($source, 'g-mill');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::group('g-mill', 'Mill renamed'), self::personRecord('l1', 'Lovage Sample', [ImportFields::groupField(0) => 'g-mill']), self::personRecord('l2', 'Lupin Sample', [ImportFields::groupField(0) => 'g-mill']));
        $certifications = $this->rows('certifications');

        $run = $this->importFrom($source);

        $this->assertSame($certifications, $this->rows('certifications'), 'Nothing is made again.');
        $this->assertSame($made->name, $made->fresh()?->name, 'A made certification is changed no more.');
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'l2')->id)->where('certification_id', $made->id)->count(), 'A new person in the group is granted it from the link.');
        $this->assertSame([], array_values(array_filter($this->differencesOf($run), static fn (array $line): bool => str_starts_with($line[2], 'A certification named'))));
    }

    public function test_an_empty_entry_makes_none_and_a_hand_entry_wins_over_the_link(): void
    {
        $source = $this->source(['readsGroups']);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);
        $this->mapGroups($source, ['g-role' => []]);
        $this->held->hold(
            $source->name(),
            self::group('g-role', 'Steward '.$this->tail()),
            self::group('g-laser', 'Laser '.$this->tail()),
            self::personRecord('m1', 'Mallow Sample', [ImportFields::groupField(0) => 'g-role', ImportFields::groupField(1) => 'g-laser']),
        );
        $this->importFrom($source);
        $person = $this->person($source, 'm1');
        $made = $this->madeFor($source, 'g-laser');
        $this->assertSame(0, $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Certification->value)->where('source_reference', 'g-role')->count(), 'An empty entry makes none.');
        $this->assertSame([$made->id], $this->stored(CertificationHolding::class)->where('person_id', $person->id)->pluck('certification_id')->all(), 'An empty entry grants none.');
        $this->mapGroups($source, ['g-role' => [], 'g-laser' => [$laser]]);

        $this->importFrom($source);

        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $laser->id)->count(), 'The hand entry wins over the link.');
    }

    public function test_a_made_certification_an_admin_deleted_grants_nothing_and_is_not_made_again(): void
    {
        $source = $this->source(['readsGroups']);
        $this->held->hold($source->name(), self::group('g-door', 'Door '.$this->tail()), self::personRecord('n1', 'Nettle Sample'));
        $this->importFrom($source);
        $made = $this->madeFor($source, 'g-door');
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->delete($made));
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::group('g-door', $made->name), self::personRecord('n1', 'Nettle Sample', [ImportFields::groupField(0) => 'g-door']));
        $certifications = $this->rows('certifications');

        $run = $this->importFrom($source);

        $this->assertSame($certifications, $this->rows('certifications'), 'It is not made again.');
        $this->assertSame(0, $this->stored(CertificationHolding::class)->where('person_id', $this->person($source, 'n1')->id)->count(), 'A deleted one grants nothing.');
        $this->assertContains(["people in the group {$made->name}, whose certifications here are deleted", 1, 0], $this->comparison($run));
    }

    public function test_a_dry_run_makes_no_certification_and_counts_and_lists_what_a_real_run_would(): void
    {
        $source = $this->source(['readsGroups']);
        $this->held->hold($source->name(), self::group('g-cnc', 'CNC '.$this->tail()), self::personRecord('o1', 'Oregano Sample', [ImportFields::groupField(0) => 'g-cnc']));
        $certifications = $this->rows('certifications');
        $links = $this->rows('import_links');

        $dry = $this->importFrom($source, dryRun: true);

        $this->assertSame([$certifications, $links], [$this->rows('certifications'), $this->rows('import_links')], 'A dry run makes nothing.');
        $made = array_values(array_filter($this->differencesOf($dry), static fn (array $line): bool => $line[1] === 'g-cnc'));
        $this->assertCount(1, $made);
        $this->assertStringStartsWith('This group was brought as a new certification here, CNC ', $made[0][2]);
        $real = $this->importFrom($source);
        $this->assertSame([$real->madeCount, $real->unchangedCount], [$dry->madeCount, $dry->unchangedCount]);
    }

    public function test_a_group_the_source_no_longer_gives_revokes_its_certification_for_its_people_and_the_certification_stays(): void
    {
        $source = $this->source(['readsGroups']);
        $this->held->hold($source->name(), self::group('g-old', 'Old tool '.$this->tail()), self::group('g-kept', 'Kept tool '.$this->tail()), self::personRecord('o1', 'Oat Sample', [ImportFields::groupField(0) => 'g-old']));
        $this->importFrom($source);
        $made = $this->madeFor($source, 'g-old');
        $person = $this->person($source, 'o1');
        $this->held->clear($source->name());
        $this->held->hold($source->name(), self::group('g-kept', 'Kept tool'), self::personRecord('o1', 'Oat Sample'));

        $run = $this->importFrom($source);

        $this->assertContains(['groups', 'g-old', 'The source no longer gives this group, so the certification made from it was revoked for everyone the import granted it to. The certification stays here.', null], $this->differencesOf($run));
        $this->assertSame(['Delete the certification here if it is not wanted', 'here'], $this->stepOf($run, 'groups', 'g-old'));
        $this->assertContains(['groups', 'o1', ImportedCertifications::REVOKED, $person->id], $this->differencesOf($run));
        $this->assertNotNull($this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $made->id)->sole()->revoked_at);
        $this->assertNull($made->fresh()?->retired_at, 'The certification stays.');
    }

    public function test_a_source_whose_settings_leave_its_groups_unread_says_so(): void
    {
        $source = $this->source(['readsGroups']);
        $why = 'The field map names no groups field, so no certification is brought.';
        $this->held->hold($source->name(), self::personRecord('p1', 'Parsley Sample'));
        $this->held->sourceOf($source->name())->leaveUnread(ImportType::Groups, $why);

        $run = $this->importFrom($source);

        $this->assertContains(['groups', '', $why, null], $this->differencesOf($run));
        $this->assertContains([ImportComparison::GROUPS_UNREAD, 1, 0], $this->comparison($run));
    }

    public function test_the_map_takes_an_empty_entry_and_refuses_one_that_names_no_certification(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $laser = $this->certification(CertificationSamples::CERTIFICATIONS['laserCutter'][0]);

        $this->assertNull($checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => [$laser->public_id]]]));
        $this->assertNull($checks->problem(ImportSettings::CERTIFICATION_MAP, []));
        $this->assertSame('The certification map is an object of import sources by name.', $checks->problem(ImportSettings::CERTIFICATION_MAP, ['a list']));
        $this->assertSame("The certification map's entry for Source is an object of the source's group ids.", $checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => [$laser->public_id]]));
        $this->assertNull($checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => []]]), 'An empty entry marks a group that is not a certification.');
        $this->assertSame("The certification map's entry for Source's group g1 is a list of certifications, empty for a group that is not a certification.", $checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => $laser->public_id]]));
        $this->assertSame("The certification map's entry for Source's group g2 names no certification here.", $checks->problem(ImportSettings::CERTIFICATION_MAP, ['Source' => ['g1' => [$laser->public_id], 'g2' => [$laser->public_id, 'AAAAAAAAAAAAAAAAAAAAAA']]]));
    }

    /**
     * Where a holding of a certification stands today.
     *
     * @param  CertificationHoldings  $holdings  The holdings.
     * @param  CertificationHolding  $holding  The holding.
     * @param  Certification  $certification  Its certification.
     */
    private function stateOf(CertificationHoldings $holdings, CertificationHolding $holding, Certification $certification): CertificationState
    {
        $last = $this->stored(CertificationGrant::class)->where('certification_holding_id', $holding->id)->orderByDesc('id')->firstOrFail();

        return $holdings->getStatus($holding, $certification->refresh(), $last, $holdings->today())->state;
    }

    /**
     * A certification of the test's own, granted by hand and renewed by a new grant, valid for a year.
     *
     * @param  string  $name  What it is called, before the test's own tail.
     */
    private function certification(string $name): Certification
    {
        return $this->app->make(Certifications::class)->create(new CertificationDetails($name.' '.$this->tail(), '', null, 365, Certification::RENEWAL_OPENS_DAYS, Certification::RENEWABLE_DAYS_AFTER_EXPIRY, [RenewalMethod::Grant], null, null));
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
     * @param  string  $externalId  The source's id.
     * @param  string  $name  Its name.
     * @param  ?string  $description  Its description; null for none.
     */
    private static function group(string $externalId, string $name, ?string $description = null): ImportedRecord
    {
        return new ImportedRecord(ImportType::Groups, $externalId, [ImportFields::NAME => $name, ImportFields::DESCRIPTION => $description]);
    }

    /**
     * The certification a run made for a group, by the link it made.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for the group.
     */
    private function madeFor(InstalledPlugin $source, string $externalId): Certification
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Certification->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Certification::class)->whereKey($link->localId())->sole();
    }

    /**
     * A person a source's record was placed on.
     *
     * @param  InstalledPlugin  $source  The source.
     * @param  string  $externalId  The source's id for them.
     */
    private function person(InstalledPlugin $source, string $externalId): Person
    {
        $link = $this->stored(ImportLink::class)->where('plugin_id', $source->recordId)->where('type', ImportLinkType::Person->value)->where('source_reference', $externalId)->sole();

        return $this->stored(Person::class)->whereKey($link->localId())->sole();
    }
}
