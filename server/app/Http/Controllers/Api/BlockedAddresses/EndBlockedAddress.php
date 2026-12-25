<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\BlockedAddresses;

use App\Models\RateLimits\BlockedAddress;
use App\Services\RateLimits\BlockedAddresses;

/**
 * End a block (SEC-7, SEC-29): it ends now, and requests from its range are answered
 * again.
 */
final readonly class EndBlockedAddress
{
    /**
     * @param  BlockedAddresses  $blocks  The blocks.
     */
    public function __construct(private BlockedAddresses $blocks) {}

    /**
     * Lift it.
     *
     * @param  BlockedAddress  $blockedAddressId  The block the path named, one that holds.
     */
    public function __invoke(BlockedAddress $blockedAddressId): null
    {
        $this->blocks->lift($blockedAddressId);

        return null;
    }
}
