<?php

declare(strict_types=1);

namespace Tests\Unit\Sessions;

use App\Support\Sessions\RegistrationTerms;
use PHPUnit\Framework\TestCase;

/**
 * A registration's terms (docs/design.md EVT-7, EVT-8): a cancel at the very instant of the deadline gives
 * back everything and one a microsecond after it gives it less the cancellation fee; a person cancels until the instant the
 * session starts; the terms of a canceled session give back everything at any moment; and whether a
 * cancel gives back everything until the start, which a move's notice tells.
 */
final class RegistrationTermsTest extends TestCase
{
    /** The cancellation fee after the deadline, in whole percent. */
    private const int FEE = 60;

    public function test_a_cancel_at_the_instant_of_the_deadline_gives_back_everything_and_after_it_less_the_fee(): void
    {
        [$deadline, $start] = self::moments();
        $terms = new RegistrationTerms($start, $deadline, $start, 24, self::FEE);

        $this->assertSame(100, $terms->refundPercentAt($deadline->modify('-1 microsecond')));
        $this->assertSame(100, $terms->refundPercentAt($deadline));
        $this->assertSame(100 - self::FEE, $terms->refundPercentAt($deadline->modify('+1 microsecond')));
        $this->assertTrue($terms->personMayCancelAt($start->modify('-1 microsecond')));
        $this->assertFalse($terms->personMayCancelAt($start));
        $this->assertFalse($terms->everythingUntilStart());
    }

    public function test_the_terms_of_a_canceled_event_give_back_everything_at_any_moment_and_keep_when_a_person_cancels(): void
    {
        [$deadline, $start] = self::moments();
        $terms = (new RegistrationTerms($start, $deadline, $start, 24, self::FEE))->givingEverything();

        $this->assertSame(100, $terms->refundPercentAt($deadline->modify('+1 hour')));
        $this->assertSame(100, $terms->refundPercentAt($start->modify('+1 day')));
        $this->assertEquals($start, $terms->fullRefundUntil);
        $this->assertFalse($terms->personMayCancelAt($start));
        $this->assertTrue($terms->everythingUntilStart());
    }

    public function test_everything_until_the_start_holds_for_a_deadline_at_the_start_or_no_fee(): void
    {
        [$deadline, $start] = self::moments();

        $this->assertTrue((new RegistrationTerms($start, $start, $start, 24, self::FEE))->everythingUntilStart(), 'Moved after the seat was taken.');
        $this->assertTrue((new RegistrationTerms($start, $deadline, $start, 24, 0))->everythingUntilStart(), 'No cancellation fee after the deadline.');
        $this->assertFalse((new RegistrationTerms($start, $deadline, $start, 24, self::FEE))->everythingUntilStart(), 'A fee after a deadline before the start.');
    }

    /**
     * A deadline and the start a day after it.
     *
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}
     */
    private static function moments(): array
    {
        $start = (new \DateTimeImmutable)->setTime(16, 0)->modify('+10 days');

        return [$start->modify('-24 hours'), $start];
    }
}
