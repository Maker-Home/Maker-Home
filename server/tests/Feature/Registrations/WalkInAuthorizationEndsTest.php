<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\Registration;
use App\Services\Sessions\SessionInstructors;
use Carbon\CarbonImmutable;

/**
 * A walk-in code made before its maker's reach over the session ends registers nobody after it
 * (docs/design.md EVT-40, EVT-11): the code ends with the relationship, as it ends once attendance is
 * submitted, and a person who registers with it is refused as with any code that no longer works.
 */
final class WalkInAuthorizationEndsTest extends WalkInsTestCase
{
    public function test_a_code_made_before_the_end_registers_nobody_after_it(): void
    {
        $session = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        $closes = $this->app->make(SessionInstructors::class)->getAuthorizationEndsAt($session->ends_at);
        $this->travelTo(CarbonImmutable::instance($closes)->subMinute());
        $code = $this->code($session, $teacher);
        $this->assertSame('open', $this->statusOf($code), 'Made while the instructor still reaches the class.');

        $this->travelTo(CarbonImmutable::instance($closes));
        $person = $this->member();
        $this->assertSame('ended', $this->statusOf($code));
        $this->assertRefusedCode($this->registerWith($person, $session, $code), 'the reach ended');
        $this->assertRefusedCode($this->buyWith($session, $code), 'the reach ended, a visitor');
        $this->assertSame(0, $this->stored(Registration::class)->where('session_id', $session->id)->where('person_id', $person->id)->count());
        $this->travelBack();
    }
}
