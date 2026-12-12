<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Events\EventMeeting;
use App\Models\Registrations\Registration;
use App\Services\Events\EventInstructors;
use Carbon\CarbonImmutable;

/**
 * An event walk-in code made before its maker's reach over the class ends registers nobody after it
 * (docs/design.md EVT-40, EVT-11): the code ends with the relationship, as it ends once attendance is
 * submitted, and a person who registers with it is refused as with any code that no longer works.
 */
final class EventWalkInAuthorizationEndsTest extends EventWalkInsTestCase
{
    public function test_a_code_made_before_the_end_registers_nobody_after_it(): void
    {
        $event = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($event, [$teacher]);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->orderBy('starts_at')->firstOrFail();
        $closes = $this->app->make(EventInstructors::class)->getAuthorizationEndsAt($meeting->ends_at);
        $this->travelTo(CarbonImmutable::instance($closes)->subMinute());
        $code = $this->code($event, $teacher);
        $this->assertSame('open', $this->statusOf($code), 'Made while the instructor still reaches the class.');

        $this->travelTo(CarbonImmutable::instance($closes));
        $person = $this->member();
        $this->assertSame('ended', $this->statusOf($code));
        $this->assertRefusedCode($this->registerWith($person, $event, $code), 'the reach ended');
        $this->assertRefusedCode($this->buyWith($event, $code), 'the reach ended, a visitor');
        $this->assertSame(0, $this->stored(Registration::class)->where('event_id', $event->id)->where('person_id', $person->id)->count());
        $this->travelBack();
    }
}
