<?php

declare(strict_types=1);

namespace Tests\Feature\EventChangeRequests;

use App\Models\Events\Event;
use App\Models\Registrations\EventPurchase;
use App\Services\Events\EventInstructors;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Registrations\WaitlistTestCase;
use Tests\Support\EventChangeRequests\ConcurrentChangeRequestApproval;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentEventPurchase;

/**
 * A visitor opening a purchase of a seat while the instructor asks for the class to be canceled, nobody
 * being signed up before (docs/design.md EVT-11, EVT-6): each in a process of its own, released together
 * from a gate. The seat is held and the request waits for an admin, or the class is canceled at once and
 * the purchase is refused, and never both.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class EventChangeAgainstPurchaseRacesTest extends WaitlistTestCase
{
    use ReleasesProcessesTogether;

    public function test_a_purchase_opened_and_an_instructors_cancel_at_once_end_in_one_of_two_ways(): void
    {
        for ($round = 0; $round < 6; $round++) {
            $event = $this->openClass(seats: 2);
            $teacher = $this->people->withSignIn();
            $this->assertTrue($this->app->make(EventInstructors::class)->set($event, [$teacher]));
            $gate = 'test.gate:changeAgainstPurchase-'.bin2hex(random_bytes(4));

            [$bought, $asked] = $this->runTogether($gate, [
                ConcurrentEventPurchase::command($event->public_id, 'buyer-'.bin2hex(random_bytes(4)).'@example.org', '192.0.2.'.($round + 10), self::CURRENCY, $gate),
                ConcurrentChangeRequestApproval::command('', $teacher->public_id, $gate, 'ask', $event->public_id),
            ]);

            $this->assertContains([$bought, $asked], [['held', 'pending'], ['eventCanceled', 'approved']], 'Round '.$round);
            $canceled = $this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at !== null;
            $held = $this->stored(EventPurchase::class)->where('event_id', $event->id)->count();
            $this->assertSame($asked === 'approved' ? [true, 0] : [false, 1], [$canceled, $held], 'Round '.$round);
        }
    }
}
