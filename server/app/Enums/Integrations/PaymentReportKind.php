<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a payment plugin's incoming call reports, as it hands it to the core's PaymentReports
 * (docs/design.md section 8.2, INT-16). A report is a prompt: where the plugin can be asked, the core
 * reads the charge itself and acts on what it reads.
 */
enum PaymentReportKind: string
{
    /** A charge moved on: settled, failed, or taken back by the payment company. */
    case Charge = 'charge';

    /** A refund moved on, one ordered here or one made at the payment company. */
    case Refund = 'refund';

    /** A payer disputed a charge with their bank, or a dispute was decided. */
    case Dispute = 'dispute';

    /** The payment company changed a saved method by itself, such as an expired card it updated. */
    case MethodUpdated = 'methodUpdated';

    /** A saved method was removed at the payment company. */
    case MethodRemoved = 'methodRemoved';
}
