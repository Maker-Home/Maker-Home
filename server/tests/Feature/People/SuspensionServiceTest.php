<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Suspensions;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Suspension;
use App\Support\Refusal;
use Carbon\CarbonImmutable;

/**
 * A suspension holds from the moment it is made until it ends or is lifted, and whether a person is
 * suspended is derived at the moment asked (docs/design.md MEM-10).
 */
final class SuspensionServiceTest extends PeopleTestCase
{
    private Suspensions $suspensions;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->suspensions = $this->app->make(Suspensions::class);
    }

    public function test_a_suspended_person_is_suspended_with_who_why_and_from_when(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        $person = $this->fixture->person();
        $admin = $this->fixture->person();

        $suspension = $this->suspensions->suspend($person, 'Left a machine running.', $admin);

        $this->assertInstanceOf(Suspension::class, $suspension);
        $this->assertTrue($this->suspensions->isSuspended($person));
        $stored = $this->stored(Suspension::class)->whereKey($suspension->id)->firstOrFail();
        $this->assertSame('Left a machine running.', $stored->reason);
        $this->assertSame($admin->id, $stored->suspended_by_person_id);
        $this->assertSame($start->toIso8601String(), $stored->starts_at->toIso8601String());
        $this->assertNull($stored->ends_at);
        $this->assertSame([['personId' => $person->public_id, 'suspensionId' => $suspension->public_id]], $this->announced(HookName::MembershipSuspended));
    }

    public function test_who_was_suspended_at_a_moment_is_answered_for_the_past_by_the_one_rule(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        $lifted = $this->fixture->person();
        $held = $this->fixture->person();
        $never = $this->fixture->person();
        $admin = $this->fixture->person();
        $this->assertInstanceOf(Suspension::class, $this->suspensions->suspend($lifted, 'Left a door open.', $admin));
        $this->assertInstanceOf(Suspension::class, $this->suspensions->suspend($held, 'Left a machine running.', $admin));
        $this->travelTo($start->addDay());
        $this->assertTrue($this->suspensions->reinstate($lifted, $admin));
        $liftedAt = CarbonImmutable::now()->toDateTimeImmutable();
        $keys = [$lifted->id, $held->id, $never->id];

        $this->assertSame([], $this->suspensions->suspendedAt($keys, $start->subSecond()->toDateTimeImmutable()), 'Before either began.');
        $this->assertEqualsCanonicalizing([$lifted->id, $held->id], $this->suspensions->suspendedAt($keys, $start->addHour()->toDateTimeImmutable()));
        $this->assertSame([$held->id], $this->suspensions->suspendedAt($keys, $liftedAt), 'The moment it was lifted is no longer held.');
        $this->assertSame([], $this->suspensions->suspendedAt([], $liftedAt));
    }

    public function test_suspending_a_suspended_person_again_changes_nothing(): void
    {
        $person = $this->fixture->suspended();
        $holding = $this->suspensions->current($person);
        $admin = $this->fixture->person();
        $this->hooks->announced = [];

        $again = $this->suspensions->suspend($person, 'Another reason.', $admin);

        $this->assertInstanceOf(Suspension::class, $again);
        $this->assertSame($holding?->id, $again->id);
        $this->assertSame(1, $this->stored(Suspension::class)->where('person_id', $person->id)->count());
        $this->assertSame([], $this->hooks->announced);
    }

    public function test_reinstating_lifts_the_suspension_and_keeps_it_as_history(): void
    {
        $person = $this->fixture->suspended();
        $admin = $this->fixture->person();

        $this->assertTrue($this->suspensions->reinstate($person, $admin));

        $this->assertFalse($this->suspensions->isSuspended($person));
        $this->assertNull($this->suspensions->current($person));
        $row = $this->stored(Suspension::class)->where('person_id', $person->id)->firstOrFail();
        $this->assertSame($admin->id, $row->lifted_by_person_id);
        $this->assertNotNull($row->ends_at);
        $this->assertSame([['personId' => $person->public_id]], $this->announced(HookName::MembershipReinstated));
        $this->assertFalse($this->suspensions->reinstate($person, $admin));
    }

    public function test_a_suspension_with_an_end_ends_by_itself(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        $person = $this->fixture->person();
        $until = $start->addWeek();

        $this->suspensions->suspend($person, 'A week off.', $this->fixture->person(), $until);

        $this->travelTo($until->subSecond());
        $this->assertTrue($this->suspensions->isSuspended($person));
        $this->travelTo($until);
        $this->assertFalse($this->suspensions->isSuspended($person));
    }

    public function test_a_suspension_that_outlasts_the_one_holding_is_made_and_counts(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        $person = $this->fixture->person();
        $admin = $this->fixture->person();
        $week = $this->suspensions->suspend($person, 'A week off.', $admin, $start->addWeek());
        $this->hooks->announced = [];

        $shorter = $this->suspensions->suspend($person, 'A day off.', $admin, $start->addDay());
        $month = $this->suspensions->suspend($person, 'A month off.', $admin, $start->addMonth());
        $open = $this->suspensions->suspend($person, 'Until the board says.', $admin);
        $again = $this->suspensions->suspend($person, 'A year off.', $admin, $start->addYear());

        $this->assertInstanceOf(Suspension::class, $week);
        $this->assertSame($week->id, $shorter instanceof Suspension ? $shorter->id : null);
        $this->assertInstanceOf(Suspension::class, $month);
        $this->assertNotSame($week->id, $month->id);
        $this->assertInstanceOf(Suspension::class, $open);
        $this->assertNull($open->ends_at);
        $this->assertSame($open->id, $again instanceof Suspension ? $again->id : null);
        $this->assertSame($open->id, $this->suspensions->current($person)?->id);
        $this->assertSame([
            ['personId' => $person->public_id, 'suspensionId' => $month->public_id],
            ['personId' => $person->public_id, 'suspensionId' => $open->public_id],
        ], $this->announced(HookName::MembershipSuspended));
        $this->travelTo($start->addYears(2));
        $this->assertTrue($this->suspensions->isSuspended($person));
    }

    public function test_a_suspension_that_ends_at_once_or_before_is_refused(): void
    {
        $start = $this->fifteenth();
        $this->travelTo($start);
        $person = $this->fixture->person();
        $admin = $this->fixture->person();
        $this->hooks->announced = [];

        foreach ([$start, $start->subMinute()] as $until) {
            $answer = $this->suspensions->suspend($person, 'Too late.', $admin, $until);
            $this->assertInstanceOf(Refusal::class, $answer);
            $this->assertSame(RefusalCode::Malformed, $answer->code);
            $this->assertArrayHasKey('until', $answer->fields);
        }

        $this->assertSame(0, $this->stored(Suspension::class)->where('person_id', $person->id)->count());
        $this->assertSame([], $this->hooks->announced);
    }
}
