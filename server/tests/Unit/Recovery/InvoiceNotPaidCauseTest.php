<?php

declare(strict_types=1);

namespace Tests\Unit\Recovery;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Notifications\Channel;
use App\Enums\Recovery\RecoveryCause;
use App\Services\Recovery\RecoveryNotices;
use App\Support\Notifications\NotificationSequence;
use App\Support\Notifications\SequenceStep;
use PHPUnit\Framework\TestCase;

/**
 * The cause of a case of a renewal by invoice not paid by its due day (docs/design.md PAY-22): it names no
 * charge, since nothing was charged; it picks the unpaid invoice's own sequence, every step of which says
 * the payment is still due and none that it did not go through; and the member is told nothing is charged
 * and how they may pay.
 */
final class InvoiceNotPaidCauseTest extends TestCase
{
    public function test_it_names_no_charge(): void
    {
        $this->assertFalse(RecoveryCause::InvoiceNotPaid->hadCharge());
        $opening = new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, 'membership1', 'person1', ['line1'], RecoveryCause::InvoiceNotPaid);
        $this->assertNull($opening->failedChargeId);

        $this->expectException(\InvalidArgumentException::class);
        new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, 'membership1', 'person1', ['line1'], RecoveryCause::InvoiceNotPaid, 'charge1');
    }

    public function test_it_picks_the_unpaid_invoice_s_own_sequence_which_says_the_payment_is_still_due(): void
    {
        $this->assertSame(RecoveryNotices::INVOICE_NOT_PAID, RecoveryNotices::sequenceOf(InvoiceLineType::MembershipTerm, RecoveryCause::InvoiceNotPaid));
        $this->assertTrue(RecoveryNotices::carriesLink(RecoveryNotices::INVOICE_NOT_PAID));
        $found = array_values(array_filter(RecoveryNotices::sequences(), static fn (NotificationSequence $sequence): bool => $sequence->key === RecoveryNotices::INVOICE_NOT_PAID));
        $this->assertCount(1, $found);
        $steps = $found[0]->defaultSteps;
        $this->assertSame([0, 3, 7], array_map(static fn (SequenceStep $step): ?int => $step->afterDays, $steps));
        $this->assertSame([RecoveryNotices::PAYMENT_PROBLEM], array_values(array_unique(array_map(static fn (SequenceStep $step): string => $step->notificationKey, $steps))), 'No step says a payment did not go through.');
        $this->assertSame([Channel::Email], $steps[0]->channels);
    }

    public function test_the_member_is_told_nothing_is_charged_and_how_to_pay(): void
    {
        $words = RecoveryNotices::whatToDo(RecoveryCause::InvoiceNotPaid, null);

        $this->assertStringContainsString('invoice', $words);
        $this->assertStringContainsString('nothing is charged', $words);
        $this->assertStringContainsString('pay it now', $words);
        $this->assertStringNotContainsString('try it again', $words, 'Nothing retries it.');
    }
}
