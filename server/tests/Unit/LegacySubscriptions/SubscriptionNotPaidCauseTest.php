<?php

declare(strict_types=1);

namespace Tests\Unit\LegacySubscriptions;

use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Recovery\RecoveryCause;
use App\Services\Recovery\RecoveryNotices;
use PHPUnit\Framework\TestCase;

/**
 * The cause of a case of a subscription the payment company runs itself that was not paid (docs/design.md
 * PAY-56, PAY-58): it names no charge, since nothing was charged here; it picks the subscription's own
 * sequence whatever the type of the thing; and the member is asked to fix it at the payment company or pay.
 */
final class SubscriptionNotPaidCauseTest extends TestCase
{
    public function test_it_names_no_charge(): void
    {
        $this->assertFalse(RecoveryCause::SubscriptionNotPaid->hadCharge());
        $opening = new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, 'membership1', 'person1', ['line1'], RecoveryCause::SubscriptionNotPaid);
        $this->assertNull($opening->failedChargeId);

        $this->expectException(\InvalidArgumentException::class);
        new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, 'membership1', 'person1', ['line1'], RecoveryCause::SubscriptionNotPaid, 'charge1');
    }

    public function test_it_picks_the_subscriptions_own_sequence(): void
    {
        $this->assertSame(RecoveryNotices::LEGACY_SUBSCRIPTION, RecoveryNotices::sequenceOf(InvoiceLineType::MembershipTerm, RecoveryCause::SubscriptionNotPaid));
        $this->assertSame(RecoveryNotices::DUES, RecoveryNotices::sequenceOf(InvoiceLineType::MembershipTerm, RecoveryCause::NoSavedMethod));
        $this->assertSame(RecoveryNotices::DUES, RecoveryNotices::sequenceOf(InvoiceLineType::MembershipTerm));
        $this->assertTrue(RecoveryNotices::carriesLink(RecoveryNotices::LEGACY_SUBSCRIPTION));
    }

    public function test_the_member_is_asked_to_fix_it_at_the_payment_company_or_pay(): void
    {
        $words = RecoveryNotices::whatToDo(RecoveryCause::SubscriptionNotPaid, null);

        $this->assertStringContainsString('payment company', $words);
        $this->assertStringContainsString('pay now', $words);
        $this->assertStringNotContainsString('try it again', $words, 'Nothing here retries it.');
    }
}
