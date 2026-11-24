<?php

declare(strict_types=1);

namespace Tests\Feature\Certifications;

use App\Contracts\Access\AccessCertifications;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Certifications\CertificationState;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Audit\MigrationWindow;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\ActedBy;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\RoleDefinition;
use Database\Fixtures\AccessCheckFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which certifications are required to enter, and the list of people kept to whether they hold them all
 * (docs/design.md MEM-22, MEM-5, CERT-2, CERT-6): listCertifications' `requiredToEnter` and listPeople's
 * `holdsCertificationsToEnter`. A certification is required to enter where an area that is not retired and
 * has no area above it marks it as required. A person holds what entering requires where each such holding
 * of theirs counts now as the access decision counts it. Each test reads the lists in a transaction it
 * rolls back, with every mark taken off the areas but its own first, so what other tests of the run marked
 * as required is not required there.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class RequiredToEnterTest extends CertificationsTestCase
{
    public function test_only_a_mark_on_an_area_with_none_above_it_that_is_not_retired_makes_a_certification_required_to_enter(): void
    {
        $as = $this->keeper()['headers'];
        $top = $this->area($as);
        $inner = $this->area($as, $top);
        $retired = $this->area($as);
        [$atTop, $inside, $unmarked, $onRetired] = [$this->certification($as), $this->certification($as), $this->certification($as), $this->certification($as)];
        $this->requireOnArea($as, $top, [[$atTop, true], [$unmarked, false]]);
        $this->requireOnArea($as, $inner, [[$inside, true]]);
        $this->requireOnArea($as, $retired, [[$onRetired, true]]);
        $this->callOperationFromRead('DELETE', '/api/v1/areas/'.$retired, headers: $as)->assertStatus(200);

        $this->alone([$top, $inner, $retired], function () use ($as, $atTop, $inside, $unmarked, $onRetired): void {
            $this->assertSame([$atTop], $this->certifications($as, true), 'Only the mark of an area with none above it counts.');
            $notRequired = $this->certifications($as, false);
            foreach ([$inside, $unmarked, $onRetired] as $id) {
                $this->assertContains($id, $notRequired);
            }
            $this->assertNotContains($atTop, $notRequired);
        });
    }

    #[Group('slow')]
    public function test_the_list_of_people_keeps_those_who_hold_every_certification_required_to_enter_as_the_access_decision_counts_it(): void
    {
        $as = $this->keeper()['headers'];
        $building = $this->area($as);
        $expiring = $this->certification($as, ['validityDays' => 30, 'renewalOpensDays' => 10, 'renewableDaysAfterExpiry' => 10, 'renewalMethods' => ['grant']]);
        $lasting = $this->certification($as);
        $this->requireOnArea($as, $building, [[$expiring, true], [$lasting, true]]);
        $word = 'Zq'.$this->ids->next()->value;
        $fixture = $this->app->make(AccessCheckFixture::class);
        $people = [];
        foreach (['current', 'due', 'notYet', 'expired', 'revoked', 'none', 'lapsedLacking'] as $case) {
            $people[$case] = $case === 'lapsedLacking' ? $fixture->lapsed("Sample {$case} {$word}") : $fixture->inGoodStanding("Sample {$case} {$word}");
        }
        foreach (['current' => 0, 'due' => -25, 'notYet' => 5, 'expired' => -35, 'revoked' => 0] as $case => $offset) {
            $this->imported($people[$case], $expiring, $this->day($offset));
            $this->imported($people[$case], $lasting, $this->day());
        }
        $holding = $this->stored(CertificationHolding::class)->where('person_id', $people['revoked']->id)->where('certification_id', $this->record($expiring)->id)->sole();
        $this->callOperationFromRead('POST', '/api/v1/certificationHoldings/'.$holding->public_id.'/revoke', ['reason' => 'Left the door propped open.'], $as)->assertStatus(200);
        $id = static fn (string $case): string => $people[$case]->public_id;
        $required = [$this->record($expiring)->id, $this->record($lasting)->id];

        $this->alone([$building], function () use ($as, $word, $id, $people, $required): void {
            $holds = $this->people($as, "search={$word}&holdsCertificationsToEnter=true");
            $lacks = $this->people($as, "search={$word}&holdsCertificationsToEnter=false");

            $this->assertEqualsCanonicalizing(array_map($id, ['current', 'due', 'notYet']), $holds, 'Current, due for renewal and a period not started yet each count.');
            $this->assertEqualsCanonicalizing(array_map($id, ['expired', 'revoked', 'none', 'lapsedLacking']), $lacks);
            foreach ($people as $case => $person) {
                $states = $this->app->make(AccessCertifications::class)->standingsOf($person, $required, new \DateTimeImmutable);
                $counts = count(array_filter($required, static fn (int $key): bool => in_array($states[$key] ?? null, [CertificationState::Current, CertificationState::DueForRenewal], true))) === count($required);
                $this->assertSame($counts, in_array($person->public_id, $holds, true), "{$case}: the filter agrees with what the access decision reads.");
            }
            $lacking = array_map($id, ['expired', 'revoked', 'none', 'lapsedLacking']);
            $this->assertSame(
                array_map($id, ['none', 'revoked', 'expired']),
                array_values(array_filter($this->people($as, 'standing=good&holdsCertificationsToEnter=false&sort=-createdAt&limit=200'), static fn (string $person): bool => in_array($person, $lacking, true))),
                'The first page of the onboarding tool: in good standing, lacking, newest first.',
            );
            $this->assertSame(array_map($id, ['none', 'revoked', 'expired']), $this->people($as, "search={$word}&standing=good&holdsCertificationsToEnter=false&sort=-createdAt"), 'A search kept to one standing keeps to the filter too.');
        });
    }

    public function test_where_nothing_is_required_to_enter_everyone_holds_it(): void
    {
        $as = $this->keeper()['headers'];
        $word = 'Zq'.$this->ids->next()->value;
        $person = $this->app->make(AccessCheckFixture::class)->inGoodStanding("Sample {$word}");

        $this->alone([], function () use ($as, $word, $person): void {
            $this->assertSame([$person->public_id], $this->people($as, "search={$word}&holdsCertificationsToEnter=true"));
            $this->assertSame([], $this->people($as, "search={$word}&holdsCertificationsToEnter=false"));
        });
    }

    public function test_a_caller_who_may_not_see_holdings_for_everyone_is_refused_the_filter_naming_the_permission(): void
    {
        $signedIn = $this->callers->admin();
        $levels = [];
        foreach (Area::cases() as $area) {
            $levels[$area->value] = $area === Area::Members ? Level::View : Level::None;
        }
        $role = $this->app->make(RoleService::class)->create(new RoleDefinition('People viewer '.$this->ids->next()->value, new AreaLevels($levels), []));
        $this->assertInstanceOf(RoleGrant::class, $this->app->make(RoleGrantService::class)->give($signedIn['person'], $role, null, ActedBy::system()));

        $this->callOperation('GET', '/api/v1/people?holdsCertificationsToEnter=false&limit=1', headers: $signedIn['headers'])->assertStatus(403)
            ->assertJsonPath('error.code', 'permissionMissing')
            ->assertJsonPath('error.devMessage', static fn (string $message): bool => str_contains($message, 'certifications.certificationHolding.view', 'certifications.certificationHolding.mine.view'));
        $this->callOperation('GET', '/api/v1/people?limit=1', headers: $signedIn['headers'])->assertStatus(200);
    }

    /**
     * Read in a transaction rolled back after it, with the marks of a certification as required taken off
     * every area but the test's own.
     *
     * @param  list<string>  $areaIds  The test's own areas.
     * @param  \Closure(): void  $work  The reads.
     */
    private function alone(array $areaIds, \Closure $work): void
    {
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function () use ($areaIds): void {
                DB::table('area_certifications')->where('required', true)
                    ->whereNotIn('area_id', DB::table('areas')->select('id')->whereIn('public_id', $areaIds === [] ? [''] : $areaIds))
                    ->update(['required' => false]);
            });
            $work();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Set what an area requires through the operation.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $areaId  The area.
     * @param  list<array{0: string, 1: bool}>  $lines  Each certification and whether it is marked as required.
     */
    private function requireOnArea(array $as, string $areaId, array $lines): void
    {
        $this->callOperationFromRead('PUT', '/api/v1/areas/'.$areaId.'/requirements', ['certifications' => array_map(static fn (array $line): array => ['certificationId' => $line[0], 'required' => $line[1]], $lines)], $as)->assertStatus(200);
    }

    /**
     * Every certification of the list, by id, kept to whether it is required to enter, every page read.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  bool  $required  The filter.
     * @return list<string>
     */
    private function certifications(array $as, bool $required): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/certifications?limit=200&requiredToEnter='.($required ? 'true' : 'false').($cursor === null ? '' : '&cursor='.$cursor), headers: $as)->assertStatus(200);
            array_push($ids, ...array_map(strval(...), (array) $page->json('items.*.id')));
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }

    /**
     * The people of the list's first page, by id.
     *
     * @param  array<string, string>  $as  The caller's headers.
     * @param  string  $query  The query.
     * @return list<string>
     */
    private function people(array $as, string $query): array
    {
        return array_values(array_map(strval(...), (array) $this->callOperation('GET', '/api/v1/people?'.$query, headers: $as)->assertStatus(200)->json('items.*.id')));
    }

    /**
     * A certification by its id.
     *
     * @param  string  $id  The id.
     */
    private function record(string $id): Certification
    {
        return $this->stored(Certification::class)->where('public_id', $id)->sole();
    }

    /**
     * A holding as an import brings it, its period starting on the day given.
     *
     * @param  Person  $person  The holder.
     * @param  string  $certificationId  The certification.
     * @param  string  $startsOn  The first day of its period, `Y-m-d`.
     */
    private function imported(Person $person, string $certificationId, string $startsOn): void
    {
        $this->assertTrue($this->app->make(CertificationHoldings::class)->grantFromImport($person, $this->record($certificationId), $startsOn));
    }
}
