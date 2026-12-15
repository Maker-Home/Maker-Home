<?php

declare(strict_types=1);

namespace App\Enums\Registrations;

/**
 * Why the money paid for the registrations of a canceled session was not given back (docs/design.md EVT-8,
 * QUE-2), worked out each time from the refund orders and the payment, never stored.
 */
enum RefundNotMadeCause: string
{
    /** The newest refund of those registrations failed at the payment company, or was settled by hand as not given back. */
    case RefundFailed = 'refundFailed';

    /** The payment was made outside this site, by cash, check or the like, so no payment company can give it back. */
    case PaidExternally = 'paidExternally';

    /** The payment company could not be asked to refund it, as when its plugin is switched off or a dispute was open. */
    case RefundRefused = 'refundRefused';
}
