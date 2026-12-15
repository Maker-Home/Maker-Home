<?php

declare(strict_types=1);

namespace Tests\Feature\SessionChangeRequests;

use App\Models\Registrations\SessionPurchase;
use App\Models\Sessions\Session;
use App\Services\Sessions\SessionInstructors;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Registrations\WaitlistTestCase;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentSessionPurchase;
use Tests\Support\SessionChangeRequests\ConcurrentChangeRequestApproval;

/**
 * A visitor opening a purchase of a seat while the instructor asks for the class to be canceled, nobody
 * being signed up before (docs/design.md EVT-11, EVT-6): each in a process of its own, released together
 * from a gate. The seat is held and the request waits for an admin, or the session is canceled at once and
 * the purchase is refused, and never both.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class SessionChangeAgainstPurchaseRacesTest extends WaitlistTestCase
{
    use ReleasesProcessesTogether;

    public function test_a_purchase_opened_and_an_instructors_cancel_at_once_end_in_one_of_two_ways(): void
    {
        for ($round = 0; $round < 6; $round++) {
            $session = $this->openClass(seats: 2);
            $teacher = $this->people->withSignIn();
            $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$teacher]));
            $gate = 'test.gate:changeAgainstPurchase-'.bin2hex(random_bytes(4));

            [$bought, $asked] = $this->runTogether($gate, [
                ConcurrentSessionPurchase::command($session->public_id, 'buyer-'.bin2hex(random_bytes(4)).'@example.org', '192.0.2.'.($round + 10), self::CURRENCY, $gate),
                ConcurrentChangeRequestApproval::command('', $teacher->public_id, $gate, 'ask', $session->public_id),
            ]);

            $this->assertContains([$bought, $asked], [['held', 'pending'], ['sessionCanceled', 'approved']], 'Round '.$round);
            $canceled = $this->stored(Session::class)->whereKey($session->id)->sole()->canceled_at !== null;
            $held = $this->stored(SessionPurchase::class)->where('session_id', $session->id)->count();
            $this->assertSame($asked === 'approved' ? [true, 0] : [false, 1], [$canceled, $held], 'Round '.$round);
        }
    }
}
