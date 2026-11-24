<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\Certifications\NewlyCertified;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Imports\ImportLink;
use App\Models\Integrations\PluginRecord;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Courses\Courses;
use App\Services\Imports\ImportLinks;
use Database\Fixtures\AreaFixture;
use Database\Fixtures\MembershipFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Permissions\CertificationSourcesTestCase;
use Tests\Support\Certifications\CarriedPermissions;

/**
 * The one-off grant-starting-certifications (docs/design.md MIG-24, MIG-22, CERT-11, CERT-15, PRM-7):
 * every member the import brought, in good standing or in grace, is granted the tour and the orientation
 * as an import grants one, once and silently. A lapsed member and one who joined here are not, a holding
 * revoked is not given back, and a dry run writes nothing. A course's instructor certification and one
 * that carries a permission are refused before anything is written, as is an id that names no
 * certification or a deleted one; a member whose import link has ended is not granted; and one made to
 * carry a permission, or deleted, while the run writes stops it. The test's database holds what other
 * tests left, so a count printed is read as a change between two runs. The clock is stopped.
 */
final class GrantStartingCertificationsTest extends CertificationSourcesTestCase
{
    use CarriedPermissions;

    /** The script's artisan name. */
    private const string COMMAND = 'mh:oneoff:grant-starting-certifications';

    private MembershipFixture $memberships;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->memberships = $this->app->make(MembershipFixture::class);
    }

    public function test_an_imported_member_in_good_standing_is_granted_both_by_import_once_and_a_second_run_changes_nothing(): void
    {
        $tour = $this->carrying([]);
        $orientation = $this->carrying([]);
        $member = $this->brought($this->holder($this->memberships->inGoodStanding()));
        $admin = $this->people->person();

        [$exit, $output] = $this->write($admin, $tour, $orientation);

        $this->assertSame(0, $exit, $output);
        foreach ([$tour, $orientation] as $certification) {
            $holding = $this->stored(CertificationHolding::class)->where('person_id', $member->id)->where('certification_id', $certification->id)->sole();
            $grant = DB::table('certification_grants')->where('certification_holding_id', $holding->id)->sole();
            $this->assertSame([GrantMethod::Import->value, null, $this->app->make(CertificationHoldings::class)->today()], [$grant->method, $grant->granted_by_person_id, $grant->period_starts_on]);
        }
        $grants = $this->grantsOf([$tour, $orientation]);

        [$again, $second] = $this->write($admin, $tour, $orientation);

        $this->assertSame(0, $again, $second);
        $this->assertStringContainsString("{$tour->name}: granted 0,", $second);
        $this->assertSame($grants, $this->grantsOf([$tour, $orientation]), 'A second run grants nothing.');
    }

    public function test_a_member_in_grace_is_granted_and_a_lapsed_member_and_one_who_joined_here_are_not(): void
    {
        $tour = $this->carrying([]);
        $grace = $this->brought($this->holder($this->memberships->inGrace()));
        $lapsed = $this->brought($this->holder($this->memberships->lapsed()));
        $joinedHere = $this->holder($this->memberships->inGoodStanding());

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame([1, 0, 0], array_map(fn (Person $person): int => $this->holdingsOf($person, $tour), [$grace, $lapsed, $joinedHere]));
    }

    public function test_a_holding_revoked_is_not_granted_again(): void
    {
        $tour = $this->carrying([]);
        $member = $this->brought($this->holder($this->memberships->inGoodStanding()));
        $this->revoke($this->grantTo($member, $tour));

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $member->id)->where('certification_id', $tour->id)->sole();
        $this->assertNotNull($holding->revoked_at);
        $this->assertSame(1, DB::table('certification_grants')->where('certification_holding_id', $holding->id)->count());
    }

    public function test_no_hook_is_written_and_no_notice_is_queued(): void
    {
        $tour = $this->carrying([]);
        $orientation = $this->carrying([]);
        $member = $this->brought($this->holder($this->memberships->inGoodStanding()));
        $admin = $this->people->person();
        $jobs = DB::table('jobs')->count();
        $hooks = count($this->hooks->announced);

        [$exit, $output] = $this->write($admin, $tour, $orientation);

        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, $this->holdingsOf($member, $tour));
        $this->assertSame([$jobs, $hooks], [DB::table('jobs')->count(), count($this->hooks->announced)], 'No notice is queued and no hook is announced.');
    }

    public function test_the_dry_run_writes_nothing_and_prints_the_counts(): void
    {
        $tour = $this->carrying([]);
        $orientation = $this->carrying([]);
        $before = $this->counts($this->dryRun($tour, $orientation), $tour);
        $this->brought($this->holder($this->memberships->inGoodStanding()));
        $this->brought($this->holder($this->memberships->inGrace()));
        $this->holder($this->memberships->inGoodStanding());
        $holder = $this->brought($this->holder($this->memberships->inGoodStanding()));
        $this->grantTo($holder, $tour);
        $holdings = $this->stored(CertificationHolding::class)->count();

        $output = $this->dryRun($tour, $orientation);

        $this->assertStringContainsString("--tour: {$tour->name} ({$tour->public_id})", $output);
        $this->assertStringContainsString("--orientation: {$orientation->name} ({$orientation->public_id})", $output);
        $this->assertStringContainsString('Dry run: nothing was written.', $output);
        $after = $this->counts($output, $tour);
        $this->assertSame([2, 1, 1], [$after[0] - $before[0], $after[1] - $before[1], $after[2] - $before[2]], 'Two more to grant, one holds it, one joined here.');
        $this->assertSame($holdings, $this->stored(CertificationHolding::class)->count());
    }

    public function test_a_course_s_instructor_certification_is_refused_a_retired_course_s_included_and_nothing_is_granted(): void
    {
        $tour = $this->carrying([]);
        $taught = $this->carrying([]);
        $this->courseTaughtBy($taught);
        $retired = $this->carrying([]);
        $this->app->make(Courses::class)->retire($this->courseTaughtBy($retired));
        $this->brought($this->holder($this->memberships->inGoodStanding()));

        foreach ([$taught, $retired] as $orientation) {
            [$exit, $output] = $this->write($this->people->person(), $tour, $orientation);

            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString("--orientation: a course names {$orientation->name} as its instructor certification, so granting it would make teachers. Nothing was done.", $output);
        }
        $this->assertSame(0, $this->stored(CertificationHolding::class)->whereIn('certification_id', [$tour->id, $taught->id, $retired->id])->count());
    }

    public function test_a_certification_that_carries_a_permission_is_refused_before_anything_is_written_one_within_a_retired_area_included(): void
    {
        $tour = $this->carrying([]);
        $fixture = $this->app->make(AreaFixture::class);
        $areaFacts = $fixture->area();
        $area = $this->stored(Area::class)->where('public_id', $areaFacts->id)->sole();
        $withinRetired = $this->carry($this->carrying([], area: $area), [Permission::AccessAreaView], PermissionsWithin::Area);
        $fixture->retireStillNamed($areaFacts);
        $carrying = $this->carry($this->carrying([]), [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]);
        $this->brought($this->holder($this->memberships->inGoodStanding()));

        foreach ([$carrying, $withinRetired] as $orientation) {
            [$exit, $output] = $this->write($this->people->person(), $tour, $orientation);

            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString("--orientation: {$orientation->name} carries permissions, so granting it to every member would give them those permissions. Nothing was done.", $output);
        }
        $this->assertSame(0, $this->stored(CertificationHolding::class)->whereIn('certification_id', [$tour->id, $carrying->id, $withinRetired->id])->count());
    }

    public function test_a_certification_made_to_carry_a_permission_while_the_run_writes_stops_it_and_nothing_more_is_granted(): void
    {
        $tour = $this->carrying([]);
        $this->brought($this->holder($this->memberships->inGoodStanding()));
        $this->brought($this->holder($this->memberships->inGoodStanding()));
        $this->afterFirstGrantOf($tour, fn (): Certification => $this->carry($tour, [Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView]));

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString("Stopped: Not granted: {$tour->name} carries permissions. Grant it by hand.", $output);
        $this->assertStringContainsString("{$tour->name}: granted 1,", $output);
        $this->assertStringContainsString('Nothing more was granted.', $output);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('certification_id', $tour->id)->count());
    }

    public function test_a_certification_deleted_while_the_run_writes_stops_it_and_is_granted_to_nobody_after(): void
    {
        $tour = $this->carrying([]);
        $this->brought($this->holder($this->memberships->inGoodStanding()));
        $this->brought($this->holder($this->memberships->inGoodStanding()));
        $this->afterFirstGrantOf($tour, function () use ($tour): void {
            $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->delete($tour));
        });

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString("Stopped: Not granted: {$tour->name} was deleted.", $output);
        $this->assertStringContainsString("{$tour->name}: granted 1,", $output);
        $this->assertStringContainsString('Nothing more was granted.', $output);
        $this->assertSame(1, $this->stored(CertificationHolding::class)->where('certification_id', $tour->id)->count());
    }

    public function test_an_unknown_or_deleted_certification_id_is_refused_and_nothing_is_granted(): void
    {
        $tour = $this->carrying([]);
        $deleted = $this->carrying([]);
        $this->assertInstanceOf(Certification::class, $this->app->make(Certifications::class)->delete($deleted));
        $member = $this->brought($this->holder($this->memberships->inGoodStanding()));
        $unknown = 'cert_'.bin2hex(random_bytes(8));

        foreach ([$unknown, $deleted->public_id] as $id) {
            [$exit, $output] = $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--orientation' => $id, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString("--orientation: no certification on file has the id {$id}, or it was deleted. Nothing was done.", $output);
        }
        $this->assertSame([0, 0], [$this->holdingsOf($member, $tour), $this->holdingsOf($member, $deleted)]);
    }

    public function test_a_member_whose_import_link_has_ended_is_not_granted(): void
    {
        $tour = $this->carrying([]);
        $ended = $this->brought($this->holder($this->memberships->inGoodStanding()));
        DB::transaction(function () use ($ended): void {
            $this->app->make(ImportLinks::class)->end($this->stored(ImportLink::class)->where('person_id', $ended->id)->sole(), ImportLinkEnd::Undone);
        });
        $live = $this->brought($this->holder($this->memberships->inGoodStanding()));

        [$exit, $output] = $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--dry-run' => 'no', '--for' => $this->people->person()->public_id]);

        $this->assertSame(0, $exit, $output);
        $this->assertSame([0, 1], [$this->holdingsOf($ended, $tour), $this->holdingsOf($live, $tour)]);
    }

    public function test_a_run_without_for_or_with_neither_option_or_one_id_for_both_is_refused(): void
    {
        $tour = $this->carrying([]);
        $member = $this->brought($this->holder($this->memberships->inGoodStanding()));
        $admin = $this->people->person()->public_id;

        foreach ([
            'A write names the person it is made for' => ['--tour' => $tour->public_id, '--dry-run' => 'no'],
            'Name the tour\'s certification, the orientation\'s, or both. Nothing was done.' => ['--dry-run' => 'no', '--for' => $admin],
            '--tour and --orientation name the same certification. Name each once. Nothing was done.' => ['--tour' => $tour->public_id, '--orientation' => $tour->public_id, '--dry-run' => 'no', '--for' => $admin],
        ] as $said => $parameters) {
            [$exit, $output] = $this->runCommand(self::COMMAND, $parameters);

            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString($said, $output);
        }
        $this->assertSame(0, $this->holdingsOf($member, $tour));
    }

    /**
     * A write run of both certifications, for a person.
     *
     * @param  Person  $for  The person it is made for.
     * @param  Certification  $tour  The tour's certification.
     * @param  Certification  $orientation  The orientation's.
     * @return array{0: int, 1: string} The exit code and the output.
     */
    private function write(Person $for, Certification $tour, Certification $orientation): array
    {
        return $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--orientation' => $orientation->public_id, '--dry-run' => 'no', '--for' => $for->public_id]);
    }

    /**
     * What a dry run of both certifications printed, which succeeded.
     *
     * @param  Certification  $tour  The tour's certification.
     * @param  Certification  $orientation  The orientation's.
     */
    private function dryRun(Certification $tour, Certification $orientation): string
    {
        [$exit, $output] = $this->runCommand(self::COMMAND, ['--tour' => $tour->public_id, '--orientation' => $orientation->public_id]);
        $this->assertSame(0, $exit, $output);

        return $output;
    }

    /**
     * The three counts a dry run printed for a certification: to grant, held already, left out.
     *
     * @param  string  $output  What the run printed.
     * @param  Certification  $certification  The certification.
     * @return array{0: int, 1: int, 2: int}
     */
    private function counts(string $output, Certification $certification): array
    {
        $matched = preg_match('/'.preg_quote($certification->name, '/').': to grant (\d+), hold or held it already (\d+), members left out because no import brought them (\d+)\./', $output, $found);
        $this->assertSame(1, $matched, $output);
        $this->assertCount(4, $found, $output);

        return [(int) $found[1], (int) $found[2], (int) $found[3]];
    }

    /**
     * The holder of a membership.
     *
     * @param  Membership  $membership  The membership.
     */
    private function holder(Membership $membership): Person
    {
        return $this->stored(Person::class)->findOrFail($membership->person_id);
    }

    /**
     * Link a person from an import source of the test's own, as the import brings them.
     *
     * @param  Person  $person  The person.
     */
    private function brought(Person $person): Person
    {
        DB::transaction(static function () use ($person): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();
        });

        return $person;
    }

    /**
     * How many holdings a person has of a certification, revoked ones included.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function holdingsOf(Person $person, Certification $certification): int
    {
        return $this->stored(CertificationHolding::class)->where('person_id', $person->id)->where('certification_id', $certification->id)->count();
    }

    /**
     * How many grants there are of some certifications.
     *
     * @param  list<Certification>  $certifications  The certifications.
     */
    private function grantsOf(array $certifications): int
    {
        return DB::table('certification_grants')->whereIn('certification_holding_id', $this->stored(CertificationHolding::class)
            ->whereIn('certification_id', array_map(static fn (Certification $certification): int => $certification->id, $certifications))->select('id'))->count();
    }

    /**
     * Do something once, right after the first grant of a certification, inside that grant's transaction.
     *
     * @param  Certification  $certification  The certification whose first grant it follows.
     * @param  \Closure(): mixed  $then  What is done.
     */
    private function afterFirstGrantOf(Certification $certification, \Closure $then): void
    {
        $after = $this->app->make(NewlyCertified::class);
        $this->app->instance(NewlyCertified::class, new class($after, $certification->id, $then) implements NewlyCertified
        {
            private bool $done = false;

            /**
             * @param  NewlyCertified  $after  What follows a grant as the application has it.
             * @param  int  $certificationKey  The certification whose first grant it follows.
             * @param  \Closure(): mixed  $then  What is done.
             */
            public function __construct(private readonly NewlyCertified $after, private readonly int $certificationKey, private readonly \Closure $then) {}

            /**
             * Follow the grant, and after the first of the certification do what was asked.
             *
             * @param  int  $certificationKey  The certification's row key.
             * @param  int  $personKey  The person's row key.
             */
            #[\Override]
            public function certified(int $certificationKey, int $personKey): void
            {
                $this->after->certified($certificationKey, $personKey);
                if (! $this->done && $certificationKey === $this->certificationKey) {
                    $this->done = true;
                    ($this->then)();
                }
            }
        });
        $this->app->forgetInstance(CertificationHoldings::class);
    }
}
