<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a transport reports back about a message it carried (docs/design.md section 14.1, MSG-6).
 */
enum DeliveryReportKind: string
{
    /** It could not be delivered. */
    case Bounced = 'bounced';

    /** The person said it was unwanted. */
    case Complained = 'complained';
}
