<?php

declare(strict_types=1);

namespace Tests\Feature\Registrations;

use App\Models\Registrations\SessionPurchase;
use App\Models\Registrations\WalkInCode;
use App\Models\Sessions\Session;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Pricing\ReleasesProcessesTogether;
use Tests\Support\Registrations\ConcurrentAttendanceSubmission;
use Tests\Support\Registrations\ConcurrentSessionPurchase;
use Tests\Support\TestClock;

/**
 * An instructor submits attendance as a visitor opens a purchase with a walk-in code (docs/design.md
 * EVT-40, EVT-10): each in a process of its own, released together from a gate, so they truly meet. Both
 * take the session's row lock, and a person paying holds no submission up: the submission is made either
 * way, and either the purchase was held first, or the code no longer lets anyone in.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class WalkInSubmissionRacesTest extends WalkInsTestCase
{
    use ReleasesProcessesTogether;

    public function test_a_submission_and_a_purchase_with_a_code_at_once_the_submission_is_made_either_way(): void
    {
        $session = $this->openClass(seats: 5);
        $teacher = $this->people->withSignIn();
        $this->teach($session, [$teacher]);
        // The session is moved to have started an hour before the test's clock, which the processes share.
        $now = CarbonImmutable::now();
        $this->byHand($session, ['starts_at' => $now->subHour(), 'ends_at' => $now->addHour()]);
        $code = $this->code($session, $teacher);
        $gate = 'test.gate:walkInSubmission-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, array_map(TestClock::carriedInto(...), [
            ConcurrentAttendanceSubmission::command($session->public_id, $teacher->public_id, self::CURRENCY, $gate),
            ConcurrentSessionPurchase::command($session->public_id, 'visitor-'.bin2hex(random_bytes(4)).'@example.org', '192.0.2.40', self::CURRENCY, $gate, $code['id']),
        ]));

        $codeKey = $this->stored(WalkInCode::class)->where('public_id', $code['id'])->sole()->id;
        $submitted = $this->stored(Session::class)->whereKey($session->id)->sole()->attendance_submitted_at !== null;
        $held = $this->stored(SessionPurchase::class)->where('walk_in_code_id', $codeKey)->count();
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
