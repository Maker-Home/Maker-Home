<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What vouched for the address stated for a caller (SEC-54, AUD-1).
 */
enum AddressVoucher: string
{
    /** The front's header, believed on the connector's own listener. */
    case Front = 'front';

    /** A frontend's key, which holds the permission to state an address. */
    case FrontendKey = 'frontendKey';

    /** Nothing: no address was stated, so only the connection's counts. */
    case None = 'none';
}
