<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\RegistrationMessage;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentRegistrationMessage;
use Tests\Support\TestClock;

/**
 * Two people of one class writing to its instructors at once, with one message left in the class's hour
 * (docs/design.md EVT-46, P12): each writes in a process of its own, released together from a gate. The
 * class's count is taken under its session's row lock, so one message is written and the other is refused as
 * over the limit.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RegistrationMessageRacesTest extends AttendanceTestCase
{
    use ReleasesProcessesTogether;

    public function test_two_messages_at_once_for_the_last_of_the_class_s_hour_one_is_written_and_the_other_refused(): void
    {
        $session = $this->aClass();
        $this->teach($session, [$this->people->withSignIn()]);
        $first = $this->registered($session);
        $second = $this->registered($session);
        $gate = 'test.gate:message-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentRegistrationMessage::command($first->public_id, 1, $gate),
            ConcurrentRegistrationMessage::command($second->public_id, 1, $gate),
        ]));

        sort($responses);
        $this->assertSame(['overLimit', 'written'], $responses);
        $this->assertSame(1, $this->stored(RegistrationMessage::class)->whereIn('registration_id', [$first->id, $second->id])->count());
    }
}
