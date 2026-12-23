<?php

declare(strict_types=1);

namespace App\Enums\Integrations;

/**
 * What a transport reports back about a message it carried (MSG-6).
 */
enum DeliveryReportType: string
{
    /** It could not be delivered. */
    case Bounced = 'bounced';

    /** The person said it was unwanted. */
    case Complained = 'complained';
}
