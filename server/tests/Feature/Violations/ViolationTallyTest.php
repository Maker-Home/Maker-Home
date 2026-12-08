<?php

declare(strict_types=1);

namespace Tests\Feature\Violations;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Violations\ViolationThreshold;
use App\Services\Violations\Violations;
use App\Services\Violations\ViolationTypes;
use App\Support\ActedBy;
use App\Support\Settings\SettingChecks;
use App\Support\Violations\ViolationSettings;
use App\Support\Violations\ViolationTypeFields;

/**
 * A person's points and the threshold they reach (docs/design.md VIO-3, VIO-4), worked out when asked: the
 * window of each violation, a withdrawal, a retired type, and the edges of each threshold.
 */
final class ViolationTallyTest extends ViolationsTestCase
{
    public function test_points_sum_the_counting_violations_and_reach_each_threshold_at_its_edge(): void
    {
        $person = $this->person();
        $tallies = $this->app->make(Violations::class);
        $type = $this->violationType(1, 365);

        $this->violationOf($person, $type);
        $this->violationOf($person, $type);
        $this->assertSame([2, ViolationThreshold::None], [$tallies->tallyOf($person)->points, $tallies->tallyOf($person)->threshold()]);
        $this->violationOf($person, $type);
        $this->assertSame([3, ViolationThreshold::Suspend], [$tallies->tallyOf($person)->points, $tallies->tallyOf($person)->threshold()]);
        $this->violationOf($person, $this->violationType(2, 365));
        $this->assertSame(ViolationThreshold::Suspend, $tallies->tallyOf($person)->threshold());
        $this->violationOf($person, $type);
        $this->assertSame([5, 6, ViolationThreshold::End], [$tallies->tallyOf($person)->counting, $tallies->tallyOf($person)->points, $tallies->tallyOf($person)->threshold()]);
    }

    public function test_a_violation_counts_for_its_days_and_a_withdrawn_one_for_nothing(): void
    {
        $person = $this->person();
        $tallies = $this->app->make(Violations::class);
        $short = $this->violationOf($person, $this->violationType(2, 10), 9);
        $withdrawn = $this->violationOf($person, $this->violationType(5, 365));
        $this->assertSame(7, $tallies->tallyOf($person)->points);

        $this->asSomeone(fn (): mixed => $tallies->withdraw($withdrawn, 'Mistaken.', ActedBy::system()));
        $this->assertSame(2, $tallies->tallyOf($person)->points);
        $this->travel(2)->days();
        $this->assertSame([0, 0], [$tallies->tallyOf($person)->counting, $tallies->tallyOf($person)->points]);
        $this->assertSame('expired', Violations::statusAt($short, $tallies->now())->value);
    }

    public function test_a_retired_or_changed_type_keeps_what_its_violations_recorded(): void
    {
        $person = $this->person();
        $type = $this->violationType(3, 365);
        $this->violationOf($person, $type);
        $types = $this->app->make(ViolationTypes::class);

        $this->asSomeone(fn (): mixed => $types->change($type, new ViolationTypeFields(points: 1, countsForDays: 1)));
        $this->asSomeone(fn (): mixed => $types->retire($type));

        $this->assertSame([3, ViolationThreshold::Suspend], [$this->app->make(Violations::class)->tallyOf($person)->points, $this->app->make(Violations::class)->tallyOf($person)->threshold()]);
    }

    public function test_the_threshold_reached_is_announced_once_in_the_recording_that_reaches_it(): void
    {
        $person = $this->person();
        $type = $this->violationType(2, 365);

        $this->violationOf($person, $type);
        $this->assertSame([], $this->announced(HookName::ViolationThresholdReached));
        $second = $this->violationOf($person, $type);
        $this->violationOf($person, $this->violationType(1, 365));
        $fourth = $this->violationOf($person, $type);

        $this->assertSame([
            ['violationId' => $second->public_id, 'personId' => $person->public_id, 'threshold' => 'suspend'],
            ['violationId' => $fourth->public_id, 'personId' => $person->public_id, 'threshold' => 'end'],
        ], $this->announced(HookName::ViolationThresholdReached));
    }

    public function test_the_persons_read_gives_the_tally_only_to_a_caller_who_reads_violations(): void
    {
        $person = $this->person();
        $this->violationOf($person, $this->violationType(3, 365));

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($this->staff([Permission::MembersPersonView, Permission::MembersViolationView])))
            ->assertStatus(200)->assertJsonPath('violations', ['counting' => 1, 'points' => 3, 'thresholdReached' => 'suspend']);
        $without = $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($this->staff([Permission::MembersPersonView])))->assertStatus(200);
        $this->assertArrayHasKey('displayName', (array) $without->json());
        $without->assertJsonMissingPath('violations');
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $this->signedIn($person))->assertStatus(200)->assertJsonMissingPath('violations');
    }

    public function test_the_ending_threshold_is_never_set_below_the_suspension_threshold(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertNull($checks->problem(ViolationSettings::END_AT_POINTS, 6));
        $this->assertSame('The ending threshold can\'t be below the suspension threshold.', $checks->problem(ViolationSettings::END_AT_POINTS, 2));
        $this->assertSame('The suspension threshold can\'t be above the ending threshold.', $checks->problem(ViolationSettings::SUSPEND_AT_POINTS, 7));
        $this->assertSame('Enter a whole number of points from 1 to 100.', $checks->problem(ViolationSettings::SUSPEND_AT_POINTS, 0));
    }
}
