<?php

declare(strict_types=1);

namespace Tests\Feature\PaymentReports;

use App\Enums\PaymentReports\PaymentReportsRefundState;
use App\Support\Payments\PaymentsSettings;

/**
 * A refund goes back through the payment company that took the payment, which the payment settings' matrix
 * is never asked about (docs/design.md PAY-4, PAY-50): with every column at No it is ordered, confirmed and
 * given back. Money moves, so the rule has its test.
 */
final class RefundWithNoColumnTest extends PaymentReportsTestCase
{
    public function test_a_refund_goes_back_through_the_plugin_that_took_the_payment_with_every_column_at_no(): void
    {
        $paid = $this->paid([1800]);
        $this->settings->set(PaymentsSettings::PLUGIN_USES, PaymentsSettings::noUses());

        $order = $this->confirmed($paid['payment'], 1800);
        $this->work();

        $this->assertSame(PaymentReportsRefundState::Succeeded, $this->fresh($order)->state);
    }
}
