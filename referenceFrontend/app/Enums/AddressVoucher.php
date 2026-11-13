<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What vouched for the address the frontend states for a person (docs/design.md SEC-54): nothing, so
 * it is the connection's own, or the front, whose header is believed on the connector's listener only.
 */
enum AddressVoucher: string
{
    case None = 'none';
    case Front = 'front';
}
