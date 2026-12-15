<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * What recorded a paid span of a membership (docs/design.md MEM-6, MEM-11, MEM-24, MIG-14, R494).
 */
enum PeriodSource: string
{
    /** A payment taken here. */
    case Payment = 'payment';

    /** The import, from the system being left. */
    case Import = 'import';

    /** An admin's assignment without charge (MEM-11). */
    case Assignment = 'assignment';

    /** The import, as a term it worked out from the source's paid membership invoices (R494). */
    case Invoices = 'invoices';

    /** The import, as a term it worked out from the payment company's record of a legacy subscription's payments (R494). */
    case ProviderPayments = 'providerPayments';

    /** The start of a first term whose days waited for a program, when its holder completed the program (MEM-24). It records a correction, never a span. */
    case ProgramCompleted = 'programCompleted';

    /** The start of a first term whose days waited for a program, when the limit on the first term's start ran out (MEM-24). It records a correction, never a span. */
    case LimitReached = 'limitReached';
}
