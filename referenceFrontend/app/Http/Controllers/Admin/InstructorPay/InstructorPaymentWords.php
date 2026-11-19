<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\InstructorPayment;
use App\ApiClient\InstructorPaymentVoid;
use App\Support\Admin\MoneyAmount;

/**
 * What a payment to an instructor says on the treasurer's page of instructor pay (docs/design.md INS-6):
 * its amount, the server's, who recorded it, and its void, each as far as the answer gives them. A person
 * whose name the caller may not see is not named; a key is called an integration key.
 */
final class InstructorPaymentWords
{
    /**
     * The payment's amount, the total the server worked out.
     *
     * @param  InstructorPayment  $payment  The payment.
     */
    public static function amount(InstructorPayment $payment): string
    {
        return MoneyAmount::shown($payment->amount->amount, $payment->amount->currency);
    }

    /**
     * Who recorded it; null where the answer names nobody.
     *
     * @param  InstructorPayment  $payment  The payment.
     */
    public static function recordedBy(InstructorPayment $payment): ?string
    {
        return match (true) {
            $payment->recordedBy !== null => $payment->recordedBy->name,
            $payment->recordedByIntegrationKeyId !== null => 'An integration key',
            default => null,
        };
    }

    /**
     * What its void says: who voided it, where the answer gives them, and why.
     *
     * @param  InstructorPaymentVoid  $void  The void.
     */
    public static function voided(InstructorPaymentVoid $void): string
    {
        $by = match (true) {
            $void->voidedBy !== null => 'Voided by '.$void->voidedBy->name,
            $void->voidedByIntegrationKeyId !== null => 'Voided by an integration key',
            default => 'Voided',
        };

        return $by.': '.$void->reason;
    }
}
