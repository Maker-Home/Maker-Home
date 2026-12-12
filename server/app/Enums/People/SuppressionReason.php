<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * Why a contact point no longer works, as a message transport reported it (docs/design.md MSG-6). A
 * point with no reason works; every later send obeys it.
 */
enum SuppressionReason: string
{
    /** The address failed: the message came back. */
    case Bounced = 'bounced';

    /** The person marked a message as unwanted. */
    case Complained = 'complained';
}
