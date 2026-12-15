<?php

declare(strict_types=1);

namespace Tests\Unit\Ledger;

use App\Enums\Ledger\InvoiceLineType;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;

/**
 * The days a line pays for (docs/design.md PAY-33, MEM-24): both days `Y-m-d`, the last on or after the first;
 * a membership's first term whose days wait for a program has a first day and no last day, and a line of any
 * other type with no last day is refused where it is billed.
 */
final class LineTermTest extends TestCase
{
    public function test_a_term_keeps_its_two_days_and_refuses_a_last_day_before_the_first_or_a_day_not_written_y_m_d(): void
    {
        $term = new LineTerm('2026-03-15', '2026-04-14');
        $this->assertSame(['2026-03-15', '2026-04-14', '2026-04-14'], [$term->startsOn, $term->endsOn, $term->lastDay()]);

        foreach ([['2026-03-15', '2026-03-14'], ['2026-02-30', null], ['2026-03-15', '15/04/2026']] as [$from, $to]) {
            try {
                new LineTerm($from, $to);
                $this->fail("{$from} to ".($to ?? 'none').' is refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_first_term_whose_days_wait_has_no_last_day_and_asking_for_one_throws(): void
    {
        $term = new LineTerm('2026-03-15', null);
        $this->assertNull($term->endsOn);

        $this->expectException(\LogicException::class);
        $term->lastDay();
    }

    public function test_only_a_membership_term_may_be_billed_with_no_last_day(): void
    {
        $item = new DueItem(InvoiceLineType::MembershipTerm, 'sampleMembership', 'Sample membership, first month from completing Sample orientation', new Money(2500, 'USD'), new LineTerm('2026-03-15', null));
        $this->assertNull($item->term?->endsOn);

        $this->expectException(\InvalidArgumentException::class);
        new DueItem(InvoiceLineType::ItemTerm, 'sampleHolding', 'Sample tote', new Money(500, 'USD'), new LineTerm('2026-03-15', null));
    }
}
