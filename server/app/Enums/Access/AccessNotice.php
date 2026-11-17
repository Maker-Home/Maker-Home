<?php

declare(strict_types=1);

namespace App\Enums\Access;

/**
 * What an allowed answer also tells the person at the reader (docs/design.md ACC-8, PAY-23, MEM-6, CERT-6):
 * it becomes the answer's second line. A tool's read gives it too, as what the tool would tell the caller.
 */
enum AccessNotice: string
{
    /** The membership is in its grace period: the person is let in and told the payment is overdue. */
    case PaymentOverdue = 'paymentOverdue';

    /** The badge was accepted for the first time from a newly enrolled phone (ACC-26). */
    case NewPhoneEnrolled = 'newPhoneEnrolled';

    /** A certification the place asks for is due for renewal: the person is let in and told it expires soon (CERT-6). */
    case CertificationExpiresSoon = 'certificationExpiresSoon';
}
