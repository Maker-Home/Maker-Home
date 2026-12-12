<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Registrations\EventPurchase;
use App\Models\Registrations\EventWalkInCode;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentAttendanceSubmission;
use Tests\Support\Registrations\ConcurrentEventPurchase;
use Tests\Support\TestClock;

/**
 * An instructor submits attendance as a visitor opens a purchase with an event walk-in code (docs/design.md
 * EVT-40, EVT-10): each in a process of its own, released together from a gate, so they truly meet. Both
 * take the event's row lock, and a person paying holds no submission up: the submission is made either
 * way, and either the purchase was held first, or the code no longer lets anyone in.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class EventWalkInSubmissionRacesTest extends EventWalkInsTestCase
{
    use ReleasesProcessesTogether;

    public function test_a_submission_and_a_purchase_with_a_code_at_once_the_submission_is_made_either_way(): void
    {
        $event = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        // The class's meeting is moved to have started an hour before the test's clock, which the processes share.
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->firstOrFail();
        $this->assertInstanceOf(EventMeeting::class, $meeting);
        $now = CarbonImmutable::now();
        $this->byHand($meeting, ['starts_at' => $now->subHour(), 'ends_at' => $now->addHour()]);
        $code = $this->code($event, $teacher);
        $gate = 'test.gate:walkInSubmission-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentAttendanceSubmission::command($event->public_id, $teacher->public_id, self::CURRENCY, $gate),
            ConcurrentEventPurchase::command($event->public_id, 'visitor-'.bin2hex(random_bytes(4)).'@example.org', '192.0.2.40', self::CURRENCY, $gate, $code['id']),
        ]));

        $codeKey = $this->stored(EventWalkInCode::class)->where('public_id', $code['id'])->sole()->id;
        $submitted = $this->stored(Event::class)->whereKey($event->id)->sole()->attendance_submitted_at !== null;
        $held = $this->stored(EventPurchase::class)->where('event_walk_in_code_id', $codeKey)->count();
        $this->assertSame('submitted', $responses[0], 'A person paying holds no submission up.');
        $this->assertTrue($submitted);
        if ($responses[1] === 'held') {
            $this->assertSame(1, $held, 'Held first.');
        } else {
            $this->assertSame('walkInCodeRefused', $responses[1], 'Submitted first, the code lets nobody in.');
            $this->assertSame(0, $held);
        }
    }
}
