<?php

declare(strict_types=1);

namespace App\Enums\BillingSwitch;

/**
 * How the first term billed here of a membership the import source bills now would be paid once it is
 * switched (docs/design.md MIG-17, PAY-8, PAY-13, MIG-27), decided in the order the billing schedule
 * decides it.
 */
enum BillerSwitchPaidBy: string
{
    /** It would not be renewed here: sponsored without charge, canceled, or ending before that term. Nothing is billed. */
    case NotRenewed = 'notRenewed';

    /** It has lapsed, past its grace, before its first term here was invoiced: the billing run leaves it out, and nothing is billed until it is renewed. */
    case Lapsed = 'lapsed';

    /** A subscription its payment company runs holds its renewal, so nothing is billed here. */
    case Subscription = 'subscription';

    /** It renews by invoice: it is invoiced, the payer is told, and nothing is charged. */
    case Invoice = 'invoice';

    /** Its payer holds a saved method that can be charged now, which the billing run charges. */
    case SavedMethod = 'savedMethod';

    /** Its payer holds no saved method that can be charged now: it is invoiced, and a case opens as for a failed payment. */
    case NoSavedMethod = 'noSavedMethod';
}
