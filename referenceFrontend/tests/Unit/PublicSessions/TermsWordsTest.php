<?php

declare(strict_types=1);

namespace Tests\Unit\PublicSessions;

use App\ApiClient\EffectiveTerms;
use App\Http\Controllers\Public\Sessions\TermsWords;
use PHPUnit\Framework\TestCase;

/**
 * A session's terms in a person's words (docs/design.md EVT-7): the closing line, from the hours before
 * the start and the cancellation fee after them, and what canceling now gives back, from the moment the full refund
 * ends, which the server states.
 */
final class TermsWordsTest extends TestCase
{
    /**
     * The terms.
     *
     * @param  int  $hours  Hours before the start until which everything is refunded.
     * @param  int  $fee  The cancellation fee after that, in whole percent.
     * @param  ?\DateTimeImmutable  $until  When the full refund ends.
     */
    private static function terms(int $hours, int $fee = 100, ?\DateTimeImmutable $until = null): EffectiveTerms
    {
        return new EffectiveTerms(0, false, $hours, $fee, false, null, $until, null);
    }

    public function test_the_closing_line_says_the_hours_as_days_where_they_are_whole_days_and_the_fee_after(): void
    {
        $starts = new \DateTimeImmutable('+10 days');

        $this->assertSame('Cancel up to two days before for a full refund.', TermsWords::closingLine(self::terms(48), $starts, true));
        $this->assertSame('Cancel up to a day before for a full refund.', TermsWords::closingLine(self::terms(24), $starts, true));
        $this->assertSame('Cancel up to 36 hours before for a full refund. After that, a cancellation fee of 50% applies.', TermsWords::closingLine(self::terms(36, 50), $starts, true));
        $this->assertSame('Cancel up to an hour before for a full refund. After that, a cancellation fee of 75% applies.', TermsWords::closingLine(self::terms(1, 75), $starts, true));
        $this->assertSame('Cancel up to 14 days before for a full refund.', TermsWords::closingLine(self::terms(336), $starts, true));
    }

    public function test_where_the_full_refund_lasts_until_the_start_the_line_says_so(): void
    {
        $starts = new \DateTimeImmutable('+10 days');

        $this->assertSame('Cancel any time before it starts for a full refund.', TermsWords::closingLine(self::terms(0), $starts, true));
        $this->assertSame('Cancel any time before it starts for a full refund.', TermsWords::closingLine(self::terms(48, 100, $starts), $starts, true), 'A move puts the end of the full refund at the start.');
        $this->assertSame('Cancel any time before it starts for a full refund.', TermsWords::closingLine(self::terms(48, 0), $starts, true));
    }

    public function test_for_a_seat_that_costs_nothing_the_line_says_when_to_cancel_and_nothing_of_a_refund(): void
    {
        $starts = new \DateTimeImmutable('+10 days');

        $this->assertSame('Cancel up to a day before.', TermsWords::closingLine(self::terms(24), $starts, false));
        $this->assertSame('Cancel up to 36 hours before.', TermsWords::closingLine(self::terms(36, 50), $starts, false), 'The fee after is not said either.');
        $this->assertSame('Cancel any time before it starts.', TermsWords::closingLine(self::terms(0), $starts, false));
        $this->assertSame('Cancel any time before it starts.', TermsWords::closingLine(self::terms(48, 100, $starts), $starts, false));
    }

    public function test_what_canceling_now_gives_back_follows_the_moment_the_server_states(): void
    {
        $now = new \DateTimeImmutable;

        $this->assertSame('Your seat is released, and everything you paid is refunded to the payment method you used. What cannot go back that way is added to your credit.', TermsWords::givenBack(self::terms(24, 100, $now->modify('+1 hour')), $now, true));
        $this->assertSame('Your seat is released. It is too close to the start for anything to be refunded.', TermsWords::givenBack(self::terms(24, 100, $now->modify('-1 hour')), $now, true));
        $this->assertSame('Your seat is released, and what you paid is refunded less a cancellation fee of 50%, to the payment method you used. What cannot go back that way is added to your credit.', TermsWords::givenBack(self::terms(24, 50, $now->modify('-1 hour')), $now, true));
        $this->assertSame('Your seat is released for someone else. There is nothing to refund.', TermsWords::givenBack(self::terms(24, 100, $now->modify('-1 hour')), $now, false));
    }
}
