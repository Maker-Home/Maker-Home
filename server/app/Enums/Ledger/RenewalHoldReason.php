<?php

declare(strict_types=1);

namespace App\Enums\Ledger;

use App\Contracts\Billing\RenewalHold;
use App\Support\Stubs\RenewalHolds;

/**
 * Each reason the billing schedule does not renew a membership by itself (docs/design.md PAY-33, PAY-59):
 * the part that owns a reason registers its {@see RenewalHold} under it in {@see RenewalHolds}, once. So
 * what must be held is named here, and `mh stubs waiting` names a reason no part has registered, since a
 * missing hold renews what must not be renewed and nothing else would say so.
 */
enum RenewalHoldReason: string
{
    /** A subscription a payment company still runs for the membership, until the member moves it (PAY-59, MIG-14). */
    case LegacySubscription = 'legacySubscription';

    /** Its last term was refunded whole with the paid-through day moved back, until an admin resumes it or the membership ends (PAY-10, R567). */
    case TermRefunded = 'termRefunded';

    /** Its last term was voided whole, until an admin resumes it or the membership ends (PAY-6). */
    case TermVoided = 'termVoided';

    /**
     * Why the renewal is held, in a short phrase for an admin, as a report of renewals lists it.
     */
    public function words(): string
    {
        return match ($this) {
            self::LegacySubscription => 'A subscription at the payment company still pays for it',
            self::TermRefunded => 'Its last term was refunded',
            self::TermVoided => 'Its last term was voided',
        };
    }
}
