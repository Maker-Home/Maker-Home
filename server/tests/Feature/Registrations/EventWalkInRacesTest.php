<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Payments\Charge;
use App\Models\Registrations\EventWalkInCode;
use App\Models\Registrations\Registration;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentRegistration;
use Tests\Support\TestClock;

/**
 * Two people at the door with one event walk-in code (docs/design.md EVT-40): each registers in a process
 * of its own, released together from a gate, so they truly meet. The code is asked under the event's row
 * lock, so one has its one seat at a full class and the other is refused that the code no longer works,
 * before any invoice or charge of theirs.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class EventWalkInRacesTest extends EventWalkInsTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_people_with_one_code_at_once_one_has_the_seat_and_the_other_is_refused(): void
    {
        $event = $this->openClass(seats: 1);
        $this->registrations->registered($event, $this->member());
        $this->work();
        $code = $this->code($event);
        $first = $this->member();
        $second = $this->member();
        $gate = 'test.gate:walkIn-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentRegistration::command($first->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, walkInCodeId: $code['id']),
            ConcurrentRegistration::command($second->public_id, $event->public_id, self::CURRENCY, $this->waiver->public_id, $this->folders->root, $gate, walkInCodeId: $code['id']),
        ]));

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['registered', 'walkInCodeRefused'], $sorted);
        $loser = $answers[0] === 'registered' ? $second : $first;
        $codeKey = $this->stored(EventWalkInCode::class)->where('public_id', $code['id'])->sole()->id;
        $this->assertSame(1, $this->stored(Registration::class)->where('event_walk_in_code_id', $codeKey)->count(), 'One seat.');
        $this->assertSame(0, $this->stored(Registration::class)->where('person_id', $loser->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $loser->id)->count(), 'Nothing is charged to the one refused.');
    }
}
