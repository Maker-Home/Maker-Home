<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

/**
 * How a piece of hardware of a type is given its key at set-up (docs/design.md HW-2, HW-4).
 */
enum HardwareKeyDelivery: string
{
    /** Shown once, as text and as a QR code, for the piece to scan, read from its input or take pasted. */
    case Scanned = 'scanned';

    /** Shown once as text, for a person to type into the piece's program on the server host, since there is no device to scan it. */
    case Typed = 'typed';

    /** Sent by the server to the piece's address on the building's network, since it has no scanner. */
    case Sent = 'sent';
}
