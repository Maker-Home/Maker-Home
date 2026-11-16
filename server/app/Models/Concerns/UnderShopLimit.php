<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Enums\Catalogue\HoldingLimitType;
use App\Support\Permissions\HoldingLimit;

/**
 * A record under the limit of the shop it belongs to (docs/design.md ACC-29, PRM-5): a holding limited
 * to a shop reaches it where it belongs to that shop, and a record that belongs to no shop is under no
 * limit, so only a caller who holds the permission for every record reaches it.
 */
trait UnderShopLimit
{
    /**
     * The public id of the shop it belongs to; null for none.
     */
    abstract public function shopPublicId(): ?string;

    /**
     * Whether it is under one of the limits: a limit to the shop it belongs to.
     *
     * @param  list<HoldingLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        $shop = $this->shopPublicId();
        if ($shop === null) {
            return false;
        }
        foreach ($limits as $limit) {
            if ($limit->equals(new HoldingLimit(HoldingLimitType::Shop, $shop))) {
                return true;
            }
        }

        return false;
    }
}
