<?php

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Contracts\People\PersonMerger;
use App\Enums\Catalogue\Permission;
use App\Enums\Memberships\MembershipWriter;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Memberships\GraceExtensionsTable;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipMetrics;
use App\Support\ActedBy;
use App\Support\Memberships\NewMembership;
use App\Support\Metrics\MetricValue;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;

/**
 * The memberships' metrics (docs/design.md REP-1, MEM-6, P6): the people in good standing now and those
 * in their grace period, an admin's extension of it included, counted in one pass as the list of people kept to each standing keeps them,
 * within the statements the source states and up to its ceiling.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class MembershipMetricsTest extends MetricsTestCase
{
    #[Group('slow')]
    public function test_of_one_person_in_each_standing_only_good_and_grace_count_each_in_its_metric(): void
    {
        $before = $this->counted();

        $this->fixture->inGoodStanding();
        $this->fixture->inGrace();
        $this->fixture->lapsed();
        $suspended = $this->people->suspended();
        $this->fixture->inGoodStanding(holder: $suspended);
        $this->people->person();

        $after = $this->counted();
        $this->assertSame($before[MembershipMetrics::GOOD] + 1, $after[MembershipMetrics::GOOD], 'The good one counts; the suspended one does not.');
        $this->assertSame($before[MembershipMetrics::GRACE] + 1, $after[MembershipMetrics::GRACE]);
    }

    #[Group('slow')]
    public function test_a_member_an_extension_holds_in_grace_past_every_plans_grace_counts_in_grace(): void
    {
        $this->freezeTime();
        $membership = $this->fixture->inGrace();
        $extended = $this->app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($this->people->person()), $this->fixture->day(60), 'Will pay when the paycheck clears.');
        $this->assertInstanceOf(GraceExtension::class, $extended);
        $this->travel(40)->days();
        $before = $this->counted();

        $this->app->make(GraceExtensionWriter::class)->clear($membership, ActedBy::person($this->people->person()));

        $this->assertSame($before[MembershipMetrics::GRACE] - 1, $this->counted()[MembershipMetrics::GRACE], 'Held in grace by the extension alone, it counted until the extension was cleared.');
    }

    #[Group('slow')]
    public function test_each_person_with_a_place_in_a_covered_household_counts_and_a_payer_outside_does_not(): void
    {
        $before = $this->counted();

        $this->fixture->family();
        $payer = $this->people->person();
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($this->people->person(), $this->fixture->plan(), $payer));
        $this->assertInstanceOf(Membership::class, $membership);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Memberships::class)->recordPeriod($membership, $this->fixture->day(-5), $this->fixture->day(25), MembershipWriter::Payment));

        $this->assertSame($before[MembershipMetrics::GOOD] + 4, $this->counted()[MembershipMetrics::GOOD], 'The three of the household and the holder, and not the holder\'s payer.');
    }

    #[Group('slow')]
    public function test_a_merged_record_counts_for_nobody(): void
    {
        $holder = $this->people->person();
        $this->fixture->inGoodStanding(holder: $holder);
        $kept = $this->people->person();
        $before = $this->counted();

        $merged = DB::transaction(fn (): Person|Refusal => $this->app->make(PersonMerger::class)->merge($kept, $holder));

        $this->assertInstanceOf(Person::class, $merged);
        $this->assertSame($before[MembershipMetrics::GOOD], $this->counted()[MembershipMetrics::GOOD], 'The membership counts once, for the person kept.');
    }

    #[Group('slow')]
    public function test_the_value_is_what_the_list_of_people_kept_to_the_standing_gives(): void
    {
        $this->fixture->inGoodStanding();
        $this->fixture->family();
        $this->fixture->inGrace();
        [, $as] = $this->signedIn([Permission::ReportsMetricView, Permission::MembersMembershipView, Permission::MembersReferralView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView]);

        $metrics = $this->metricsOf($as);

        $this->assertSame($this->listed('good', $as), $metrics[MembershipMetrics::GOOD]['value'] ?? null);
        $this->assertSame($this->listed('grace', $as), $metrics[MembershipMetrics::GRACE]['value'] ?? null);
        $this->assertFalse($metrics[MembershipMetrics::GOOD]['valueIsMore']);
    }

    public function test_with_the_ceiling_lowered_the_values_say_they_are_more(): void
    {
        $this->fixture->inGoodStanding();
        $this->fixture->inGoodStanding();
        $this->fixture->inGoodStanding();
        $source = new MembershipMetrics($this->app->make(MembershipStandings::class), $this->app->make(MembershipDays::class), $this->app->make(GraceExtensionsTable::class), 2);

        $values = $this->valuesOf($source);

        $this->assertTrue($values[MembershipMetrics::GOOD]->valueIsMore);
        $this->assertTrue($values[MembershipMetrics::GRACE]->valueIsMore);
        $this->assertLessThanOrEqual(2, $values[MembershipMetrics::GOOD]->value + $values[MembershipMetrics::GRACE]->value);
        $this->assertFalse($this->valuesOf($this->app->make(MembershipMetrics::class))[MembershipMetrics::GOOD]->valueIsMore, 'Under the ceiling the values are whole.');
    }

    public function test_a_reading_runs_no_more_statements_than_the_source_states_with_batches_of_people(): void
    {
        for ($made = 0; $made < 3; $made++) {
            $this->fixture->inGoodStanding();
            $this->fixture->family();
        }
        $this->people->suspended();
        $source = new MembershipMetrics($this->app->make(MembershipStandings::class), $this->app->make(MembershipDays::class), $this->app->make(GraceExtensionsTable::class), 4);

        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        $before = $statements;
        $values = $this->valuesOf($source);
        $ran = $statements - $before;

        $this->assertTrue($values[MembershipMetrics::GOOD]->valueIsMore, 'The ceiling was reached, so every batch it allows was read.');
        $this->assertGreaterThan(0, $ran);
        $this->assertLessThanOrEqual($source->statements(), $ran);
    }

    /**
     * Both metrics as the source counts them now.
     *
     * @return array<string, int>
     */
    private function counted(): array
    {
        return array_map(static fn (MetricValue $value): int => $value->value, $this->valuesOf($this->app->make(MembershipMetrics::class)));
    }

    /**
     * Both metrics of a source, by key.
     *
     * @param  MembershipMetrics  $source  The source.
     * @return array<string, MetricValue>
     */
    private function valuesOf(MembershipMetrics $source): array
    {
        $values = [];
        foreach ($source->read([MembershipMetrics::GOOD, MembershipMetrics::GRACE], now()->toDateTimeImmutable()) as $value) {
            $values[$value->key] = $value;
        }

        return $values;
    }

    /**
     * How many people the list of people kept to a standing gives, read to its end.
     *
     * @param  string  $standing  The standing.
     * @param  array<string, string>  $as  The caller's headers.
     */
    private function listed(string $standing, array $as): int
    {
        $count = 0;
        $cursor = null;
        do {
            $response = $this->callOperation('GET', '/api/v1/people?limit=200&standing='.$standing.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $as)->assertStatus(200);
            $count += count((array) $response->json('items'));
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $count;
    }
}
